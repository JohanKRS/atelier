<p align="center">
  <img src="assets/icon.svg" width="84" height="84" alt="">
</p>

<h1 align="center">Atelier</h1>

<p align="center">
  A private studio for pictures and stories made with AI, on your own server.<br>
  <a href="README.pt-BR.md">Leia em português</a>
</p>

![The gallery: a library of generated pictures, grouped by day](docs/screenshots/gallery.webp)

Atelier is a small web app you put on any PHP host and keep for yourself. You bring your own API keys, and everything you make stays with you: the pictures, the prompts and the stories, all encrypted with your password.

It began as a tidy place for image generations and slowly turned into a workshop. There's a gallery that remembers every version of every picture, a writer that plans and writes whole books with you, a proper reader for them, and comics and visual novels made from the same stories.

## Pictures

Describe what you want, pick a shape and a quality, and generate. Atelier works with OpenAI's GPT Image models, with Nano Banana if you add a Google key, and with the open MiniMax H3-Image on your own GPU.

- **Edit by describing.** Say what should change, paint over the part you mean, or bring in other pictures from your library as references (`@1`, `@2`).
- **One-click helpers.** Upscale, expand the canvas, make it photoreal, enhance it, or clean up noise and stray lines.
- **Nothing gets lost.** Every edit becomes a new version in a tree. Go back, compare with the original, or branch off in another direction.
- **A library you can find things in.** Albums, favourites, stacks, hidden pictures, search by prompt, sort by size or shape. Videos too: drop in a clip, pick a frame and edit it.
- **Videos with sound, on your own GPU.** Start from text, pin pictures at the first frame, the last one or any second in between, bring pictures, videos and sounds as references, or start from a video: continue it, follow its movement, or replace a part of it. A prompt helper rewrites your idea the way the model (MiniMax H3) understands best. It runs on a GPU you rent by the hour, such as Google Colab: a notebook there takes the requests, sends the videos to your library and turns itself off when you stop.
- **Pictures on your own GPU, with LoRAs.** On the same notebook, MiniMax H3-Image makes pictures with every tool above, at up to 16 MP and with no cost per picture, plus the LoRAs you pick from Hugging Face or Civitai. See [Videos, pictures, voices, music and 3D models on a GPU](docs/install.md#videos-pictures-voices-music-and-3d-models-on-a-gpu-google-colab).

![A lighthouse and its edits, in the version tree](docs/screenshots/versions.webp)

## Stories

Start a story by telling the writer what you'd like to read. The writer is Claude, GPT or Gemini, whichever you prefer, and you can switch in the middle of a conversation.

- **It plans before it writes.** The whole arc goes into a hidden plan, so the twists stay twists, and a story bible keeps track of people, places and rules.
- **Chapter by chapter, at your pace.** Ask for the next chapter, a rewrite, a different ending or a small fix to one line. Or write a chapter yourself.
- **It illustrates as it goes.** Pictures inside the chapters, covers in a few styles to choose from, and character and place sheets so faces stay the same from one chapter to the next.
- **It gets to know you.** Tell it once what you enjoy as a reader, and it keeps notes on what it notices.

![The story window: the chapters, the text with an illustration, and the conversation with the writer](docs/screenshots/writer.webp)

When it's time to read, open the reader: pages or scroll, dark, black, sepia or light, the type and size you like, and it remembers where you stopped. Any story can also be downloaded as an EPUB.

![The reader in sepia, with the opening pages of chapter one](docs/screenshots/reader.webp)

## Comics, manga and visual novels

The same story can become something else.

- **Comics and manga.** The writer adapts chapters into pages: a script for every panel, a storyboard, a lettering sample, and then the drawn page. Download the result as PDF or CBZ.
- **Visual novels.** Scenes with choices, variables and several endings, with sprites, backgrounds and CGs. Play it right in the browser, then export a Ren'Py project ready to run.

## Voices and music

The **Audio** section makes voices and songs with open models on the same Colab GPU: five voice models (cloning your own voice too) and four music models, each with its pros, cons and the GPU it needs. Write the lyrics once and Atelier sends them in the form each model reads. Versions as a tree, music albums, covers and posters from the image generator, and a sound editor.

## 3D models

**Make 3D** turns a picture of the library into a 3D model on the same GPU: a textured mesh (Pixal3D or TRELLIS.2, a GLB for Blender, games, printing and AR) or a gaussian splat (Idol or TripoSplat, which run on a T4). For a model from text, generate the picture first. The built-in viewer turns it around, saves any view as a picture with a transparent background, and downloads the file.

![A manga page next to its storyboard and its panel-by-panel script](docs/screenshots/comics.webp)

## And also

- **Claude can use it too.** A built-in MCP server lets Claude, or any MCP client, use the whole studio: make, edit, clean, crop, expand and upscale pictures, run Fotorrealista and Melhorar, keep the library and its albums, ask the GPU for pictures, videos, voices, songs and 3D models, and work on your stories with the same tools the app's writer has.
- **Private by design.** Each account's library is encrypted with a key of its own that its password opens. An administrator can give a forgotten password a new one, which also lets them in, unless the account turns that off; then not even the admin can look inside. No analytics, no trackers, no outside fonts. The only calls that leave your server go to the AI providers you chose.
- **Room for a few people.** One install can hold several accounts, each with its own library and keys. One Colab notebook can serve them all: an account shares its GPU, the others say yes, and each one's videos, pictures, voices, songs and 3D models still go to its own library.
- **Knows what things cost.** An estimate before you generate, the real cost afterwards, and, if you like, a running balance for each provider.
- **In English and Brazilian Portuguese.**

## Getting started

You need a web host with PHP 8.2 or newer and HTTPS. There's no database server to set up, no Composer and no build step: it's PHP, SQLite and plain JavaScript.

1. Download the zip from the [latest release](https://github.com/JohanKRS/atelier/releases/latest) and upload what's inside to your site. Copy `config.example.php` to `config.php` and set a long random `setup_token`.
2. Open the site, enter that token and create the first account.
3. In **Settings › API keys**, add your OpenAI key. Claude and Gemini keys are optional; they power the writer.

[docs/install.md](docs/install.md) has the rest: requirements, web server settings, long requests, MCP, moving, backups and tests.

## About the screenshots

Everything in them was made for this page. The pictures are simple illustrations drawn in code, standing in for what your models will make, and *The Keeper of Gull Rock* is a short original story written for the demo.

## License

[MIT](LICENSE)
