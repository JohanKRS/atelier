<?php
declare(strict_types=1);
namespace Studio;

/**
 * One GPU for several accounts: an account (the host) offers its GPU worker to other accounts of the installation, and
 * each of them (a guest) says yes in its own Settings › GPU. From then on the host's notebook also takes the guest's GPU
 * requests, with the host's token, and sends the results to the guest's library.
 *
 * The worker needs the guest's library key for that (the requests and what they start from are sealed with it, and so is
 * what they make). The guest seals it, in a request of its own, to the public key of the host's worker token; the secret
 * key of that pair is sealed only with the token's random secret, which lives in the notebook, never on the server. So
 * neither the host's password nor an administrator opens a guest's library this way: only the token, while the guest
 * keeps saying yes and the host keeps offering. Each sealed copy starts with the fingerprint of the public key it was made
 * for, so a copy made for an older token is seen as missing and made again on the guest's next request.
 *
 * gpu_shares: host_id, guest_id, offered (the host's switch), accepted (the guest's answer: null not yet, 1 yes, 0 no),
 * sealed (the guest's key for the host's current token), created, answered.
 */
final class GpuShares
{
    public function __construct(private Vault $vault) {}

    private static function fingerprint(string $public): string { return sodium_crypto_generichash($public, '', 16); }

    /** Whether a sealed copy was made for this public key of a worker token. */
    private static function current(mixed $sealed, mixed $public): bool
    {
        return is_string($public) && strlen($public) === SODIUM_CRYPTO_BOX_PUBLICKEYBYTES && is_string($sealed) && strlen($sealed) > 16
            && hash_equals(self::fingerprint($public), substr($sealed, 0, 16));
    }

    /**
     * What a share is now. on: the host's notebook takes the guest's requests; ask: the guest hasn't answered; off: the
     * guest said no; waiting: the guest said yes, and it starts once the host's notebook has connected with a token of this
     * version (a token made before it has no key pair yet) and the guest has made a request since.
     */
    private static function state(array $r): string
    {
        if ($r['accepted'] === null) return 'ask';
        if ((int)$r['accepted'] !== 1) return 'off';
        return self::current($r['sealed'], $r['box_public']) ? 'on' : 'waiting';
    }

    /**
     * The host's list: every other account, whether this GPU is offered to it and how it stands.
     * @return list<array{id:string,name:string,on:bool,state:?string}>
     */
    public function offers(string $hostId): array
    {
        $q = $this->vault->db->prepare('SELECT u.id, u.name, s.offered, s.accepted, s.sealed, w.box_public FROM users u
            LEFT JOIN gpu_shares s ON s.host_id=:host AND s.guest_id=u.id LEFT JOIN gpu_workers w ON w.user_id=:host
            WHERE u.id<>:host ORDER BY u.created, u.rowid');
        $q->execute([':host'=>$hostId]);
        return array_map(fn(array $r) => ['id'=>(string)$r['id'], 'name'=>(string)$r['name'], 'on'=>(int)($r['offered'] ?? 0) === 1,
            'state'=>(int)($r['offered'] ?? 0) === 1 ? self::state($r) : null], $q->fetchAll());
    }

    /**
     * The guest's list: the accounts that offer their GPU to it.
     * @return list<array{host:string,name:string,state:string,since:int}>
     */
    public function received(string $guestId): array
    {
        $q = $this->vault->db->prepare('SELECT s.host_id, s.accepted, s.sealed, s.created, s.answered, u.name, w.box_public FROM gpu_shares s
            JOIN users u ON u.id=s.host_id LEFT JOIN gpu_workers w ON w.user_id=s.host_id WHERE s.guest_id=? AND s.offered=1 ORDER BY s.created, u.name');
        $q->execute([$guestId]);
        return array_map(fn(array $r) => ['host'=>(string)$r['host_id'], 'name'=>(string)$r['name'], 'state'=>self::state($r),
            'since'=>(int)($r['answered'] ?? $r['created'])], $q->fetchAll());
    }

    /** Whether the account uses a GPU another account offers it: its GPU requests then have a notebook that can take them. */
    public function uses(string $guestId): bool
    {
        $q = $this->vault->db->prepare('SELECT 1 FROM gpu_shares WHERE guest_id=? AND offered=1 AND accepted=1 LIMIT 1');
        $q->execute([$guestId]);
        return $q->fetchColumn() !== false;
    }

    /**
     * The host offers its GPU to an account, or stops offering it. Stopping keeps the guest's answer (and its sealed
     * copy, which the worker no longer uses), so offering again needs no new yes.
     */
    public function offer(string $hostId, string $guestId, bool $on): void
    {
        Vault::validId($guestId);
        if ($guestId === $hostId) throw new HttpError(422, t('Your own requests already go to your GPU.'));
        $q = $this->vault->db->prepare('SELECT 1 FROM users WHERE id=?'); $q->execute([$guestId]);
        if ($q->fetchColumn() === false) throw new HttpError(404, t('User not found.'));
        $this->vault->db->prepare('INSERT INTO gpu_shares(host_id,guest_id,offered,created) VALUES(?,?,'.($on ? 1 : 0).',?) ON CONFLICT(host_id,guest_id) DO UPDATE SET offered=excluded.offered')
            ->execute([$hostId, $guestId, time()]);
    }

    /**
     * The guest's answer: yes seals its library key for the host's token at once (when the token has its key pair), no
     * drops the sealed copy, so the host's notebook can't open this library anymore.
     */
    public function answer(string $guestId, string $guestKey, string $hostId, bool $use): void
    {
        Vault::validId($hostId);
        $q = $this->vault->db->prepare('SELECT offered FROM gpu_shares WHERE host_id=? AND guest_id=?'); $q->execute([$hostId, $guestId]);
        $offered = $q->fetchColumn();
        if ($offered === false || ($use && (int)$offered !== 1)) throw new HttpError(404, t('This account no longer shares its GPU with you.'));
        $this->vault->db->prepare($use ? 'UPDATE gpu_shares SET accepted=1, answered=? WHERE host_id=? AND guest_id=?'
            : 'UPDATE gpu_shares SET accepted=0, answered=?, sealed=NULL WHERE host_id=? AND guest_id=?')->execute([time(), $hostId, $guestId]);
        if ($use) $this->prepare($guestId, $guestKey);
    }

    /**
     * A new account that an administrator makes with "Use my GPU too", as with the OpenAI key: its key is at hand, so it is
     * offered and says yes at once. It can say no in its own Settings › GPU.
     */
    public function give(string $hostId, string $guestId, string $guestKey): void
    {
        $this->vault->db->prepare('INSERT INTO gpu_shares(host_id,guest_id,offered,accepted,created,answered) VALUES(?,?,1,1,?,?)
            ON CONFLICT(host_id,guest_id) DO UPDATE SET offered=1, accepted=1, answered=excluded.answered')->execute([$hostId, $guestId, time(), time()]);
        $this->prepare($guestId, $guestKey);
    }

    /**
     * Run with the requests that carry the account's key (a page request, the GPU polling or an MCP call): for each host it
     * said yes to, seals its library key for the host's current token when the copy is missing or was made for an older
     * one. Does nothing (one small query) once all of it is in place.
     */
    public function prepare(string $guestId, string $guestKey): void
    {
        $q = $this->vault->db->prepare('SELECT s.host_id, s.sealed, w.box_public FROM gpu_shares s LEFT JOIN gpu_workers w ON w.user_id=s.host_id WHERE s.guest_id=? AND s.accepted=1');
        $q->execute([$guestId]);
        $u = $this->vault->db->prepare('UPDATE gpu_shares SET sealed=CAST(? AS BLOB) WHERE host_id=? AND guest_id=? AND accepted=1');
        foreach ($q->fetchAll() as $r) {
            $public = $r['box_public'];
            if (!is_string($public) || strlen($public) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES || self::current($r['sealed'], $public)) continue;
            $u->execute([self::fingerprint($public).sodium_crypto_box_seal($guestKey, $public), $r['host_id'], $guestId]);
        }
    }

    /**
     * The accounts the host's worker serves besides the host: those it offers its GPU to that said yes, with their library
     * keys opened with the token's key pair ($box). A copy that doesn't open, or opens a key that isn't the account's, is
     * left out.
     * @return array<string,array{user:array,key:string}> by account id
     */
    public function members(string $hostId, string $box): array
    {
        $public = sodium_crypto_box_publickey($box);
        // Only the key pair of the host's current token.
        $q = $this->vault->db->prepare('SELECT box_public FROM gpu_workers WHERE user_id=? AND token_id IS NOT NULL'); $q->execute([$hostId]);
        $current = $q->fetchColumn(); $q->closeCursor();
        if (!is_string($current) || !hash_equals($current, $public)) return [];
        $q = $this->vault->db->prepare('SELECT s.sealed, u.* FROM gpu_shares s JOIN users u ON u.id=s.guest_id WHERE s.host_id=? AND s.offered=1 AND s.accepted=1 ORDER BY s.created');
        $q->execute([$hostId]);
        $out = [];
        foreach ($q->fetchAll() as $r) {
            if (!self::current($r['sealed'], $public)) continue;
            $key = sodium_crypto_box_seal_open(substr((string)$r['sealed'], 16), $box);
            if ($key === false || strlen($key) !== 32) continue;
            if ($r['box_secret'] !== null) {
                try { Crypto::open((string)$r['box_secret'], $key, 'box:'.$r['id']); }
                catch (\Throwable) { sodium_memzero($key); continue; }
            }
            unset($r['sealed']);
            $out[(string)$r['id']] = ['user'=>$r, 'key'=>$key];
        }
        return $out;
    }
}
