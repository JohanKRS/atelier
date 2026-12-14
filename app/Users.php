<?php
declare(strict_types=1);
namespace Studio;

/**
 * Accounts. Each account has its own random library key, wrapped with its password (Argon2id) and, when MCP access
 * is on, with a random token. Images, requests and the OpenAI key of an account are encrypted with its key, so one
 * account can neither list nor decrypt another's library.
 *
 * Password recovery by an administrator: an account that allows it (all do, until they turn it off in Settings › Name
 * and password) also keeps its library key sealed to the recovery public key (escrow), and every administrator holds
 * the recovery secret, sealed to a key pair of their own (box_public, and box_secret sealed with their library key).
 * So an administrator can give such an account a new password without anything in it being lost, and can then open
 * it; an account that turned it off stays closed even to them. Each sealed copy starts with the fingerprint of the
 * recovery public key it was made for, so a copy made for an older one is seen as missing and made again.
 */
final class Users
{
    public function __construct(private Vault $vault) {}

    public function count(): int { return (int)$this->vault->db->query('SELECT COUNT(*) FROM users')->fetchColumn(); }

    public function find(string $id): ?array
    {
        $q = $this->vault->db->prepare('SELECT * FROM users WHERE id=?'); $q->execute([$id]);
        return $q->fetch() ?: null;
    }

    public function findByName(string $name): ?array
    {
        $q = $this->vault->db->prepare('SELECT * FROM users WHERE name=?'); $q->execute([trim($name)]);
        return $q->fetch() ?: null;
    }

    /** The only account, so a single-user installation can still be unlocked with the password alone. */
    public function only(): ?array
    {
        $rows = $this->vault->db->query('SELECT * FROM users LIMIT 2')->fetchAll();
        return count($rows) === 1 ? $rows[0] : null;
    }

    /** @return list<array> what the administrator sees: no keys, no content */
    public function all(): array
    {
        $counts = array_column($this->vault->db->query('SELECT user_id, COUNT(*) AS n FROM images WHERE deleted IS NULL GROUP BY user_id')->fetchAll(), 'n', 'user_id');
        return array_map(fn(array $u) => $this->summary($u) + ['images'=>(int)($counts[$u['id']] ?? 0)],
            $this->vault->db->query('SELECT * FROM users ORDER BY created, rowid')->fetchAll());
    }

    /** recovery: off (the account turned it off), ready (an administrator can give it a new password) or pending (it allows it, and it is ready after its next request). */
    public function summary(array $u): array
    {
        return ['id'=>$u['id'], 'name'=>$u['name'], 'admin'=>(bool)$u['admin'], 'created'=>(int)$u['created'], 'has_key'=>$u['api_key'] !== null,
            'mcp'=>$u['mcp_id'] === null ? null : ['created'=>(int)$u['mcp_created'], 'used'=>$u['mcp_used'] === null ? null : (int)$u['mcp_used']],
            'recovery'=>(int)$u['recoverable'] !== 1 ? 'off' : (self::current($u['escrow'], $this->recoveryPublic()) ? 'ready' : 'pending')];
    }

    public function adminCount(): int { return (int)$this->vault->db->query('SELECT COUNT(*) FROM users WHERE admin=1')->fetchColumn(); }

    public static function cleanName(string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($name === '' || mb_strlen($name) > 40 || !preg_match('/\A[\p{L}\p{N}][\p{L}\p{N} ._@-]*\z/u', $name)) {
            throw new HttpError(422, t('Use a user name of up to 40 characters, with letters, numbers, spaces, periods, hyphens, @ or underscores.'));
        }
        return $name;
    }

    public static function checkPassword(string $p): void
    { if (strlen($p) < 12 || strlen($p) > 1024) throw new HttpError(422, t('Use a password between 12 and 1,024 characters.')); }

    /** Creates an account for an existing library key. The caller generates the key and runs the transaction if needed. */
    public function create(string $name, string $password, string $key, bool $admin = false): array
    {
        $name = self::cleanName($name); self::checkPassword($password);
        if ($this->findByName($name)) throw new HttpError(409, t('A user with that name already exists.'));
        $id = bin2hex(random_bytes(16));
        [$salt, $wrapped] = self::wrap($key, $password);
        $q = $this->vault->db->prepare('INSERT INTO users(id,name,salt,wrapped_key,epoch,admin,created) VALUES(?,?,?,CAST(? AS BLOB),?,?,?)');
        try { $q->execute([$id, $name, $salt, $wrapped, bin2hex(random_bytes(16)), $admin ? 1 : 0, time()]); }
        catch (\PDOException $e) { if (str_contains($e->getMessage(), 'UNIQUE')) throw new HttpError(409, t('A user with that name already exists.')); throw $e; }
        // Ready for password recovery from the start (Users::prepare does the rest on its first request).
        $this->makeBox($id, $key);
        $public = $this->recoveryPublic();
        if ($public !== null) $this->vault->db->prepare('UPDATE users SET escrow=CAST(? AS BLOB) WHERE id=?')->execute([self::fingerprint($public).sodium_crypto_box_seal($key, $public), $id]);
        return $this->find($id);
    }

    /** @return array{0:string,1:string} base64 salt and the key sealed with the password */
    private static function wrap(string $key, string $password): array
    {
        $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES); $derived = Crypto::derive($password, $salt);
        try { return [base64_encode($salt), Crypto::seal($key, $derived, 'vault-key:v1')]; }
        finally { sodium_memzero($derived); }
    }

    /** Wraps the key with a new password and signs out the account's other sessions. */
    public function setPassword(string $id, string $key, string $password): void
    {
        self::checkPassword($password);
        [$salt, $wrapped] = self::wrap($key, $password);
        $q = $this->vault->db->prepare('UPDATE users SET salt=?,wrapped_key=CAST(? AS BLOB),epoch=? WHERE id=?');
        $q->execute([$salt, $wrapped, bin2hex(random_bytes(16)), $id]);
    }

    public function unwrap(array $user, string $password): string
    {
        $salt = base64_decode((string)$user['salt'], true);
        if ($salt === false || strlen($salt) !== SODIUM_CRYPTO_PWHASH_SALTBYTES) throw new HttpError(401, t('Wrong user name or password.'));
        $derived = Crypto::derive($password, $salt);
        try { return Crypto::open((string)$user['wrapped_key'], $derived, 'vault-key:v1'); }
        catch (\Throwable) { throw new HttpError(401, t('Wrong user name or password.')); }
        finally { sodium_memzero($derived); }
    }

    public function rename(string $id, string $name): void
    {
        $name = self::cleanName($name);
        $other = $this->findByName($name);
        if ($other && $other['id'] !== $id) throw new HttpError(409, t('A user with that name already exists.'));
        try { $this->vault->db->prepare('UPDATE users SET name=? WHERE id=?')->execute([$name, $id]); }
        catch (\PDOException $e) { if (str_contains($e->getMessage(), 'UNIQUE')) throw new HttpError(409, t('A user with that name already exists.')); throw $e; }
    }

    /**
     * Removes the account and everything in its library: images, requests, previews, download links and stories (their
     * chapters, conversations, comic pages and visual novel scenes go with them, by foreign key).
     */
    public function delete(string $id, ?array $actor = null, ?string $actorKey = null): void
    {
        $db = $this->vault->db;
        $target = $this->find($id);
        if ($target && (int)$target['admin'] === 1 && $this->adminCount() <= 1) throw new HttpError(409, t('There must always be at least one administrator. Make another user an administrator first.'));
        $recovery = $actor !== null && $actorKey !== null && $target && $this->holds($target) ? $this->recoveryPair($actor, $actorKey) : null;
        $q = $db->prepare('SELECT id FROM images WHERE user_id=?'); $q->execute([$id]); $images = $q->fetchAll(\PDO::FETCH_COLUMN);
        $q = $db->prepare('SELECT id FROM jobs WHERE user_id=?'); $q->execute([$id]); $jobs = $q->fetchAll(\PDO::FETCH_COLUMN);
        $q = $db->prepare('SELECT id FROM uploads WHERE user_id=?'); $q->execute([$id]); $uploads = $q->fetchAll(\PDO::FETCH_COLUMN);
        $db->exec('BEGIN IMMEDIATE');
        try {
            foreach (['stories'=>'user_id','images'=>'user_id','albums'=>'user_id','jobs'=>'user_id','links'=>'user_id','uploads'=>'user_id','spend'=>'user_id','users'=>'id'] as $table => $column) $db->prepare("DELETE FROM $table WHERE $column=?")->execute([$id]);
            // What the account's upgrades noted (Stories::adoptAlbums), its GPU worker and the GPUs it shared or was shared.
            $db->prepare('DELETE FROM settings WHERE name=?')->execute([Stories::ADOPTED.$id]);
            $db->prepare('DELETE FROM gpu_workers WHERE user_id=?')->execute([$id]);
            $db->prepare('DELETE FROM gpu_shares WHERE host_id=? OR guest_id=?')->execute([$id, $id]);
            $db->exec('COMMIT');
        } catch (\Throwable $e) { $db->exec('ROLLBACK'); throw $e; }
        foreach ($images as $image) foreach (['full','thumb','video'] as $variant) @unlink($this->vault->dir."/blobs/$image-$variant.enc");
        foreach ($uploads as $upload) @unlink($this->vault->dir."/blobs/$upload-video.part");
        foreach ($jobs as $job) foreach (['preview','inputs'] as $part) @unlink($this->vault->dir."/blobs/job-$job-$part.enc");
        // The recovery secret it held goes with it: a new one, so a copy kept elsewhere opens nothing made from now on.
        if ($recovery !== null) $this->rotate($recovery);
    }

    /**
     * A new MCP token for the account, replacing any earlier one. The token is shown once: the server stores only a
     * lookup id and the account key sealed with the token's random secret.
     */
    public function issueToken(string $id, string $key): string
    {
        $lookup = bin2hex(random_bytes(12)); $secret = random_bytes(32);
        $q = $this->vault->db->prepare('UPDATE users SET mcp_id=?,mcp_key=CAST(? AS BLOB),mcp_created=?,mcp_used=NULL WHERE id=?');
        $q->execute([$lookup, Crypto::seal($key, $secret, "mcp:$lookup"), time(), $id]);
        return 'igm_'.$lookup.'_'.sodium_bin2base64($secret, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    public function revokeToken(string $id): void
    { $this->vault->db->prepare('UPDATE users SET mcp_id=NULL,mcp_key=NULL,mcp_created=NULL,mcp_used=NULL WHERE id=?')->execute([$id]); }

    /** @return ?array{0:array,1:string} the account and its key, or null for an unknown or revoked token */
    public function resolveToken(string $token): ?array
    {
        if (!preg_match('/\Aigm_([a-f0-9]{24})_([A-Za-z0-9_-]{43})\z/D', $token, $m)) return null;
        $q = $this->vault->db->prepare('SELECT * FROM users WHERE mcp_id=?'); $q->execute([$m[1]]); $user = $q->fetch(); $q->closeCursor();
        if (!$user) return null;
        try { $key = Crypto::open((string)$user['mcp_key'], sodium_base642bin($m[2], SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING), 'mcp:'.$m[1]); }
        catch (\Throwable) { return null; }
        if ((int)$user['mcp_used'] < time() - 60) {
            try { $this->vault->db->prepare('UPDATE users SET mcp_used=? WHERE id=?')->execute([time(), $user['id']]); } catch (\PDOException) { /* only a statistic */ }
        }
        return [$user, $key];
    }

    /**
     * An administrator gives or takes away the role. Nothing of the account changes but that: its library, stories,
     * keys and MCP token stay as they are. There is always at least one administrator. A new administrator gets the
     * recovery secret from the one who made them so; one who stops being an administrator loses theirs, and the secret
     * changes (when the one acting holds it) so that a copy kept elsewhere opens nothing made from then on.
     */
    public function setAdmin(array $actor, string $actorKey, string $id, bool $admin): array
    {
        $db = $this->vault->db;
        $recovery = $this->recoveryPair($actor, $actorKey);
        $db->exec('BEGIN IMMEDIATE');
        try {
            $target = $this->find($id);
            if (!$target) throw new HttpError(404, t('User not found.'));
            $was = (int)$target['admin'] === 1;
            if ($was && !$admin) {
                $q = $db->prepare('SELECT COUNT(*) FROM users WHERE admin=1 AND id<>?'); $q->execute([$id]);
                if ((int)$q->fetchColumn() === 0) throw new HttpError(409, t('There must always be at least one administrator. Make another user an administrator first.'));
            }
            if ($was !== $admin) $db->prepare('UPDATE users SET admin=?, recovery_key=CASE WHEN ?=1 THEN recovery_key END WHERE id=?')->execute([$admin ? 1 : 0, $admin ? 1 : 0, $id]);
            $db->exec('COMMIT');
        } catch (\Throwable $e) { $db->exec('ROLLBACK'); throw $e; }
        if ($recovery !== null && $was !== $admin) {
            if ($admin) $this->share($recovery);
            elseif ($this->holds($target)) $this->rotate($recovery);
        }
        if ($recovery !== null) sodium_memzero($recovery);
        return $this->find($id);
    }

    /** An administrator gives another account a new password, opening its library key with the recovery secret. */
    public function resetPassword(array $actor, string $actorKey, string $id, string $password): void
    {
        self::checkPassword($password);
        [$target, $key] = $this->recoveredKey($actor, $actorKey, $id);
        try { $this->setPassword($target['id'], $key, $password); }
        finally { sodium_memzero($key); }
    }

    /** Refuses, as resetPassword would, when this administrator can't give that account a new password. */
    public function checkReset(array $actor, string $actorKey, string $id): void
    { [, $key] = $this->recoveredKey($actor, $actorKey, $id); sodium_memzero($key); }

    /** @return array{0:array,1:string} the account and its library key, opened with the recovery secret */
    private function recoveredKey(array $actor, string $actorKey, string $id): array
    {
        if ($id === $actor['id']) throw new HttpError(409, t('To change your own password, use Name and password.'));
        $target = $this->find($id);
        if (!$target) throw new HttpError(404, t('User not found.'));
        if ((int)$target['recoverable'] !== 1) throw new HttpError(409, t('{name} turned off password recovery by an administrator, so only their current password opens their library.', ['name'=>$target['name']]));
        $recovery = $this->recoveryPair($actor, $actorKey);
        if ($recovery === null) throw new HttpError(409, t('You do not have the recovery key yet. It arrives when an administrator who has it opens Settings › Users.'));
        try { $key = $this->openEscrow($target, $recovery); }
        finally { sodium_memzero($recovery); }
        if ($key === null) throw new HttpError(409, t('{name}\'s password can be changed after they next sign in (or use their MCP access) with this version.', ['name'=>$target['name']]));
        return [$target, $key];
    }

    /** The account's own choice: whether an administrator can give it a new password (and so open it). */
    public function setRecoverable(array $user, string $key, bool $on): array
    {
        $this->vault->db->prepare('UPDATE users SET recoverable=?, escrow=NULL WHERE id=?')->execute([$on ? 1 : 0, $user['id']]);
        return $this->prepare($this->find($user['id']), $key);
    }

    /** Whether this administrator holds the recovery secret, so they can give other accounts a new password. */
    public function canRecover(array $actor, string $actorKey): bool
    {
        $pair = $this->recoveryPair($actor, $actorKey);
        if ($pair === null) return false;
        sodium_memzero($pair); return true;
    }

    /**
     * Run with the requests that carry the account's key (a session or an MCP token): makes what recovery needs and is
     * missing, and does nothing once all of it is in place. The account gets its own key pair; an administrator whose
     * installation has no recovery key yet, or whose last holder is gone, makes a new one; an administrator who holds
     * it gives it to the other administrators still without it; and an account that allows recovery seals its library
     * key to it (again when the recovery key changed). Returns the account as it is afterwards.
     */
    public function prepare(array $user, string $key): array
    {
        $changed = false;
        if ($user['box_public'] === null || $user['box_secret'] === null) { $this->makeBox($user['id'], $key); $changed = true; $user = $this->find($user['id']); }
        $public = $this->recoveryPublic();
        if ((int)$user['admin'] === 1) {
            if ($public === null || (!$this->holds($user, $public) && !$this->anyHolder($public))) { $this->newRecovery($user['id']); $changed = true; $user = $this->find($user['id']); $public = $this->recoveryPublic(); }
            if ($public !== null && $this->holds($user, $public) && $this->waiting($public)) {
                $pair = $this->recoveryPair($user, $key);
                if ($pair !== null) { $this->share($pair); sodium_memzero($pair); }
            }
        }
        if ((int)$user['recoverable'] === 1 && $public !== null && !self::current($user['escrow'], $public)) {
            $this->vault->db->prepare('UPDATE users SET escrow=CAST(? AS BLOB) WHERE id=? AND recoverable=1')->execute([self::fingerprint($public).sodium_crypto_box_seal($key, $public), $user['id']]);
            $changed = true;
        } elseif ((int)$user['recoverable'] !== 1 && $user['escrow'] !== null) {
            $this->vault->db->prepare('UPDATE users SET escrow=NULL WHERE id=?')->execute([$user['id']]);
            $changed = true;
        }
        return $changed ? ($this->find($user['id']) ?? $user) : $user;
    }

    private function recoveryPublic(): ?string
    {
        $public = $this->vault->get('recovery_public');
        return $public !== null && strlen($public) === SODIUM_CRYPTO_BOX_PUBLICKEYBYTES ? $public : null;
    }
    private static function fingerprint(string $public): string { return sodium_crypto_generichash($public, '', 16); }
    /** Whether a sealed copy was made for this recovery public key. */
    private static function current(mixed $sealed, ?string $public): bool
    { return $public !== null && is_string($sealed) && strlen($sealed) > 16 && hash_equals(self::fingerprint($public), substr($sealed, 0, 16)); }
    /** Whether the account is an administrator holding the current recovery secret. */
    private function holds(array $user, ?string $public = null): bool
    { return (int)$user['admin'] === 1 && self::current($user['recovery_key'], $public ?? $this->recoveryPublic()); }
    private function anyHolder(string $public): bool
    {
        foreach ($this->vault->db->query('SELECT recovery_key FROM users WHERE admin=1 AND recovery_key IS NOT NULL')->fetchAll(\PDO::FETCH_COLUMN) as $sealed) if (self::current($sealed, $public)) return true;
        return false;
    }
    /** Whether an administrator with a key pair is still without the current recovery secret. */
    private function waiting(string $public): bool
    {
        foreach ($this->vault->db->query('SELECT recovery_key FROM users WHERE admin=1 AND box_public IS NOT NULL')->fetchAll(\PDO::FETCH_COLUMN) as $sealed) if (!self::current($sealed, $public)) return true;
        return false;
    }

    private function makeBox(string $id, string $key): void
    {
        $pair = sodium_crypto_box_keypair(); $secret = sodium_crypto_box_secretkey($pair);
        $this->vault->db->prepare('UPDATE users SET box_public=CAST(? AS BLOB), box_secret=CAST(? AS BLOB) WHERE id=? AND (box_public IS NULL OR box_secret IS NULL)')
            ->execute([sodium_crypto_box_publickey($pair), Crypto::seal($secret, $key, "box:$id"), $id]);
        sodium_memzero($pair); sodium_memzero($secret);
    }

    /** The recovery key pair, when the account is an administrator holding the current one. */
    private function recoveryPair(array $user, string $key): ?string
    {
        $user = $this->find($user['id']) ?? $user;
        $public = $this->recoveryPublic();
        if ($public === null || !$this->holds($user, $public) || $user['box_public'] === null || $user['box_secret'] === null) return null;
        try { $secret = Crypto::open((string)$user['box_secret'], $key, 'box:'.$user['id']); }
        catch (\Throwable) { return null; }
        $box = sodium_crypto_box_keypair_from_secretkey_and_publickey($secret, (string)$user['box_public']); sodium_memzero($secret);
        $recovery = sodium_crypto_box_seal_open(substr((string)$user['recovery_key'], 16), $box); sodium_memzero($box);
        if ($recovery === false || strlen($recovery) !== SODIUM_CRYPTO_BOX_SECRETKEYBYTES || !hash_equals($public, sodium_crypto_box_publickey_from_secretkey($recovery))) return null;
        $pair = sodium_crypto_box_keypair_from_secretkey_and_publickey($recovery, $public); sodium_memzero($recovery);
        return $pair;
    }

    /** The account's library key from its sealed copy, checked against its own key pair; null when there is none for the current recovery key. */
    private function openEscrow(array $target, string $pair): ?string
    {
        if (!self::current($target['escrow'], sodium_crypto_box_publickey($pair)) || $target['box_secret'] === null) return null;
        $key = sodium_crypto_box_seal_open(substr((string)$target['escrow'], 16), $pair);
        if ($key === false || strlen($key) !== 32) return null;
        try { Crypto::open((string)$target['box_secret'], $key, 'box:'.$target['id']); }
        catch (\Throwable) { sodium_memzero($key); return null; }
        return $key;
    }

    /** Gives the recovery secret to every administrator with a key pair who doesn't have it. */
    private function share(string $pair): void
    {
        $public = sodium_crypto_box_publickey($pair); $secret = sodium_crypto_box_secretkey($pair);
        $q = $this->vault->db->prepare('UPDATE users SET recovery_key=CAST(? AS BLOB) WHERE id=? AND admin=1');
        foreach ($this->vault->db->query('SELECT id, box_public, recovery_key FROM users WHERE admin=1 AND box_public IS NOT NULL')->fetchAll() as $admin) {
            if (!self::current($admin['recovery_key'], $public)) $q->execute([self::fingerprint($public).sodium_crypto_box_seal($secret, (string)$admin['box_public']), $admin['id']]);
        }
        sodium_memzero($secret);
    }

    /** A first recovery key (or a new one when nobody holds the last): this administrator holds it, and the others with a key pair too. */
    private function newRecovery(string $id): void
    {
        $db = $this->vault->db;
        $pair = sodium_crypto_box_keypair();
        $db->exec('BEGIN IMMEDIATE');
        try {
            // Another request may have made one meanwhile.
            $public = $this->recoveryPublic();
            if ($public === null || !$this->anyHolder($public)) {
                $this->vault->set('recovery_public', sodium_crypto_box_publickey($pair));
                $this->share($pair);
            }
            $db->exec('COMMIT');
        } catch (\Throwable $e) { $db->exec('ROLLBACK'); throw $e; }
        finally { sodium_memzero($pair); }
    }

    /**
     * A new recovery key in place of this one: every copy of a library key made for the old one is sealed again for
     * the new one, and the administrators (as they are now) get the new secret.
     */
    private function rotate(string $old): void
    {
        $db = $this->vault->db;
        $oldPublic = sodium_crypto_box_publickey($old);
        $pair = sodium_crypto_box_keypair(); $public = sodium_crypto_box_publickey($pair);
        $db->exec('BEGIN IMMEDIATE');
        try {
            if ($this->recoveryPublic() === $oldPublic) {
                $q = $db->prepare('UPDATE users SET escrow=CAST(? AS BLOB) WHERE id=?');
                foreach ($db->query('SELECT * FROM users WHERE escrow IS NOT NULL AND recoverable=1')->fetchAll() as $user) {
                    $key = $this->openEscrow($user, $old);
                    $q->execute([$key === null ? null : self::fingerprint($public).sodium_crypto_box_seal($key, $public), $user['id']]);
                    if ($key !== null) sodium_memzero($key);
                }
                $this->vault->set('recovery_public', $public);
                $db->exec("UPDATE users SET recovery_key=NULL");
                $this->share($pair);
            }
            $db->exec('COMMIT');
        } catch (\Throwable $e) { $db->exec('ROLLBACK'); throw $e; }
        finally { sodium_memzero($pair); }
    }
}
