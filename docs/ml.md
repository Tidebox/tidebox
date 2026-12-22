# Machine learning (optional)

Tidebox can use **tidebox-ml**, a small service in `ml/`, to analyse photos:
search by content, text in pictures, faces. It is optional: without it
Tidebox works exactly the same and the ML features stay hidden. The plan
and the phases are in `docs/plan/tidebox-ml.md`.

## What runs where

```
Tidebox ── tidebox:ml-scan (every 5 min) ── HTTP + token ──> tidebox-ml
   │                                                          (Python)
   └── ml_analyses, ml_settings, ml_embeddings (clip), ml_texts (ocr),
       ml_faces + ml_people (faces)
```

- The service is stateless: it receives a picture and answers with numbers.
  It never reads Tidebox's database or files.
- Tidebox sends the 2048 px preview of a photo when it has one, else the
  original when it is a small JPEG, PNG or WebP, else the 480 px thumbnail.
- Nothing leaves the server; the models are files on disk.

## Install the service

See `ml/README.md`. In short:

```sh
cd ml
python3 -m venv .venv && .venv/bin/pip install .
TIDEBOX_ML_TOKEN=$(openssl rand -hex 32) .venv/bin/tidebox-ml   # 127.0.0.1:8091
```

Docker: `docker build -t tidebox-ml ml/` (an install made by
`install/install.sh`: `./tidebox ml on`, `docs/install.md`). Bare metal: the systemd unit
`deploy/systemd/tidebox-ml.service` (virtualenv in `/opt/tidebox-ml`,
settings in `/etc/tidebox-ml.env`).

## On ARM

The image is published for `linux/arm64` as well as `linux/amd64`: the
same code, the same ONNX models (they are platform-independent), every
dependency from its aarch64 wheel. What changes is speed:

- **Apple M chips** (Docker Desktop on a Mac): about as fast as a modern
  x86 CPU with AVX2.
- **Raspberry Pi 5 (Cortex-A76) and similar boards**: it works, but the
  first analysis of a large library is slow; a Pi 4 (Cortex-A72) is slower
  still. The installer's time estimate for ARM boards (about 1 s of one
  core per photo) is a guess until it is measured on a real Pi 5.
- Memory: the service needs about 1 GB besides Tidebox; the installer
  recommends it on an ARM board only with 8 GB of RAM and 4 threads, and
  proposes "no" below that. `./tidebox ml on` turns it on later anyway.
- After the first analysis only new photos are processed, so the slow
  part is once.
- If `tidebox:ml-scan` stops with "The ML service cannot be reached" while
  `/health` answers, one photo took longer than `TIDEBOX_ML_TIMEOUT` (60 s):
  raise it in `.env` (e.g. 180) and `./tidebox start`. Seen only under
  emulation so far (OCR of a 1600×1200 picture: 92 s in QEMU).

## Connect Tidebox

In `.env`:

| Setting | Default | What |
| --- | --- | --- |
| `TIDEBOX_ML_URL` | empty (off) | address of the service, e.g. `http://127.0.0.1:8091` |
| `TIDEBOX_ML_TOKEN` | empty | the token the service was started with |
| `TIDEBOX_ML_TASKS` | `clip,ocr,faces` | tasks this instance may run at all |
| `TIDEBOX_ML_TIMEOUT` | `60` | seconds for one request |

Then:

- `php artisan tidebox:doctor` shows `ml service`;
- Settings > Intelligence shows the state, the tasks (faces is off until
  the owner switches it on), pause, the progress, and "Analyse again";
- the scheduler runs `tidebox:ml-scan --seconds=240` every five minutes in
  the background while `TIDEBOX_ML_URL` is set.

## Models

The service loads models from `TIDEBOX_ML_MODELS_DIR` (default `models/`
in the folder it is started from: start it from `ml/`, or set it).
They are not in the repository.

| Task | Folder | Model | Licence |
| --- | --- | --- | --- |
| `clip` | `clip-xlmr-b32/` | OpenCLIP xlm-roberta-base-ViT-B-32, LAION-5B (`laion5b_s13b_b90k`), multilingual | MIT |
| `ocr` | none: inside the `rapidocr` package | PaddleOCR PP-OCRv6 small (detection, recognition) via RapidOCR | Apache 2.0 |
| `faces` | `faces/` | OpenCV Zoo YuNet 2023mar (detection, 230 KB) + SFace 2021dec (recognition, 37 MB) | MIT (YuNet), Apache 2.0 (SFace) |

Make the `clip` files once with `ml/tools/export_clip.py` (instructions at
the top of the script: a throwaway virtualenv with PyTorch, about 2 GB of
downloads). It writes `visual.onnx` (picture side, 350 MB), `textual.onnx`
(text side, weights in 8 bits, 280 MB), `tokenizer.json`, `LICENSE` and a
`manifest.json` with the SHA-256 of each file, and checks the export
against PyTorch. Copy the folder to the server's models folder. The
service needs about 1 GB of memory with both sides loaded.

The `faces` files are downloaded as they are, from the OpenCV Zoo on
Hugging Face (pinned commits), with `tidebox-ml fetch-models [folder]`
(default: the models folder). Each file is checked against its pinned
SHA-256 before it is put in place; files already there are kept. The two
LICENSE files come with them. The Docker image downloads them while it is
built and looks for them in `/opt/tidebox-ml/models` (setting
`TIDEBOX_ML_BUNDLED_MODELS_DIR`) when the mounted models folder has none,
so faces work in Docker with nothing to copy.

## Search by content and similar shots (`clip`)

- Every photo gets a 512-number vector (`ml_embeddings`, base64 float32).
  A search text gets one too (`POST /v1/text-embed`), in any language;
  photos are ranked by cosine. The scan is done in PHP: no database
  extension, the same on PostgreSQL and sqlite, well under a second for a
  personal library. pgvector is not needed.
- Scores (`App\Services\Ml\MlEmbeddings`, `PhotoContentSearch`): the
  cosine to the search text minus the cosine to a neutral text ("una
  foto"). Raw cosines of this model sit around 0.15 to 0.25 for matches
  and non-matches alike; the margin is what tells them apart. A match
  needs 0.06 and at most 0.06 below the best one; the row above the file
  search results shows matches from 0.07 (a nonsense word reaches about
  0.06). Measured on a real library of
  368 photos.
- Web: search field on the gallery (when the service has analysed
  photos), results page `/photos/search?q=`, a row of photos above the file
  search results. API: `GET /api/v1/photos/search` (capability
  `photo_content_search`, docs/mobile-api.md).
- Duplicates: tier "Similar shots": photos taken within 10 minutes of each
  other with vectors at least 0.92 alike. They are different pictures, so
  they are not added to the space to reclaim and "Apply suggestions" is
  not offered there.

## Text in pictures (`ocr`)

- The service reads the text of every photo (signs, receipts, screenshots,
  scans of paper) with RapidOCR and the PP-OCRv6 small models, which come
  with the `rapidocr` Python package: nothing to download or copy, the
  task is available as soon as the service is installed. It reads Latin
  text with accents (Italian, English...) as well as Chinese and Japanese.
  About 150 MB of memory and one to two seconds per photo on a home CPU.
- Lines read with less than 0.6 confidence, or with fewer than two letters
  and digits (a round shape read as "O"), are dropped. The rest is kept in
  `ml_texts` (one row per photo that has text, lines joined with newlines,
  at most 20,000 characters); a photo with no text has no row.
- File search: each word of the query may be found in the name or in that
  text, on the web and in the API (`GET /api/v1/search`). On PostgreSQL the
  text has a trigram index like the names, with the same case and accent
  folding.
- The details panel of a picture shows "Text in the picture", with a copy
  button. API: `GET /api/v1/files/{id}/text` (capability `picture_text`).
- Switched off in Settings > Intelligence, the texts are kept but neither
  searched nor shown; "Analyse again" deletes them and reads every photo
  again.
- Not yet: scanned PDFs (only pictures are read) and matching a scan to the
  document it came from in Duplicates.

## People (`faces`)

Off until the owner switches it on in Settings > Intelligence.

- **The service** finds faces with YuNet (OpenCV `FaceDetectorYN`, score
  0.8 or more, at least 40 px, at most 40 per photo, on the picture shrunk
  to 1600 px), aligns each one on its five landmarks and turns it into 128
  numbers with SFace (OpenCV `FaceRecognizerSF`). For each face it also
  sends a 160 px WebP crop and the sharpness of the aligned face. About
  0.1 second per photo on a home CPU; the whole service with only faces
  loaded used about 330 MB of memory after 300 photos.
- **Tidebox** keeps every face in `ml_faces` (box, score, sharpness,
  vector, crop) and groups them in `ml_people` as photos are analysed: a
  face joins the person whose average face is closest when the cosine
  reaches 0.5 (`MlFaces::JOIN_SIMILARITY`), else it starts a new person.
  Faces smaller than 48 px or blurrier than 25 are kept but not grouped
  (they would make groups drift). The value was set on a real library of
  160 photos: lower values put different people in one group; with 0.5
  one person may be split in two groups, which one merge fixes.
- **Photos > People** lists named people first, then unnamed ones with at
  least 3 photos. The owner can name a person (typing a name that already
  exists offers to merge), merge several, hide them (their faces stay, so
  the same person does not come back), pick the face used as their photo,
  and in a person's Faces tab move wrong faces to another person or to a
  new one. Faces moved by hand stay where they were put. A person's page
  lists their photos, with the usual viewer, download and add-to-album.
- Face crops are served by `GET /photos/people/faces/{face}` (owner only,
  cached for a week). Nothing about faces leaves the server.
- "Analyse again" deletes the faces and the unnamed people; named and
  hidden people stay and find their faces again in the new analysis.
  Switched off, the People tab and pages go away and the data is kept.
- Not yet: People in the mobile API (capability `ml_people`), search by
  person, eyes closed in the burst advice.

## Photo quality and bursts (no service needed)

These run in Tidebox itself, with ffmpeg, so they work without tidebox-ml.

- **Quality.** `tidebox:fingerprints` (every 5 minutes, after the
  fingerprints, in the time left) measures each photo once: the picture
  (2048 px preview, else a small original, else the thumbnail) is fitted in
  a 1024 px box and turned grey by ffmpeg, then PHP reads two histograms.
  - Sharpness: variance of the Laplacian over an 8×8 grid, averaged over
    the sharpest quarter of the blocks (a sharp subject on a soft
    background still counts as sharp).
  - Exposure: mean brightness, the share of crushed blacks and blown
    highlights, contrast.
  - Score 0-100: 65% sharpness, 35% exposure. Notes: "blurry" (sharpness
    below 25), "dark" (mean below 0.18 or more than 30% crushed), "bright"
    (mean above 0.85 or more than 30% blown).
  - Stored in `file_quality`, keyed by the picture it measured: a new
    preview measures the photo again. Without ffmpeg nothing is measured
    and the advice works as before. `--no-quality` skips the pass.
- **Better "keep this one".** For copies of one picture, resolution,
  original format and name still come first; quality breaks ties. For
  shots (Bursts, Similar shots) quality comes right after starred and
  shared: the advice says "sharpest", "well exposed" or "best quality" and
  marks the others "blurry", "less sharp", "dark" or "too bright". It only
  compares scores when every shot in the group has one.
- **Bursts.** Photos with a capture date, taken at most 4 seconds after
  the one before, with the same camera when both say which, and either a
  perceptual hash within 20 bits or, when the service gave vectors, a CLIP
  cosine of at least 0.85. The Bursts tab lists them with the best shot
  pre-selected; one button keeps the chosen shots and moves the others to
  the trash (undo in the toast).
- **Keep them all.** A burst or similar-shots group the owner keeps whole
  is remembered (`duplicate_dismissals`, by the set of files) and not shown
  again; undo in the toast. After a cleanup that keeps two or more shots,
  what is left is remembered the same way. A group that gains or loses a
  file comes back, because it is a different set.
- Not done: eyes closed. It needs face landmarks (P4) and an eye-state
  model with a clean licence.

## The command

`php artisan tidebox:ml-scan [--task=clip] [--limit=N] [--seconds=N]`

Analyses the photos still to do for the tasks each account switched on
and the service offers. Accounts take turns of up to 10 photos each
(`--chunk`), so one large library does not hold back the others, and each
run starts with the account after the one served last. A photo is analysed again when its content changes,
after "Analyse again", or after a failure (three attempts at most). When
the service stops answering, the command stops; after three failed calls
in a row Tidebox rests for five minutes before trying again.

## Status by phase

| Phase | State |
| --- | --- |
| P1: service, settings page, bookkeeping | done |
| P2: `clip` (search by content, similar shots) | done |
| P3: `ocr` (text in pictures, search) | done |
| P4: `faces` (People) | done |
| P5: quality scores, bursts (in Tidebox, no service) | done |
