# tidebox-ml

The optional machine-learning service of Tidebox: a small, stateless HTTP
service that turns a picture into numbers (image embeddings, text found in
it, faces). Tidebox works without it; with it, it can find similar shots,
search photos by what they show, read text in screenshots and scans, and
group people. CPU only, no call ever leaves your server.

Licence: AGPL-3.0-or-later, like Tidebox. Every model it uses can be
redistributed freely, commercial use included (see `tidebox_ml/tasks.py`
and `docs/plan/tidebox-ml.md`).

## Status

| Task | What it returns | State |
| --- | --- | --- |
| `clip` | a 512-number vector of the picture (search by content, similar shots) | built (P2), needs model files |
| `ocr` | the text in the picture, line by line, with confidence and box | built (P3), models included in the `rapidocr` package |
| `faces` | each face: box, landmarks, 128-number embedding, sharpness, 160 px crop | built (P4), model files from `tidebox-ml fetch-models` |

## Run it

```sh
python3 -m venv .venv
.venv/bin/pip install .                    # Windows: .venv\Scripts\pip install .
export TIDEBOX_ML_TOKEN=$(openssl rand -hex 32)
.venv/bin/tidebox-ml                       # listens on 127.0.0.1:8091
```

Then in Tidebox's `.env`:

```dotenv
TIDEBOX_ML_URL=http://127.0.0.1:8091
TIDEBOX_ML_TOKEN=<the same token>
```

With Docker: `docker build -t tidebox-ml ml/`, then run it with
`TIDEBOX_ML_TOKEN` and `TIDEBOX_ML_HOST=0.0.0.0`, publishing the port on
localhost or a private network only. A systemd unit for bare-metal hosts is
in `deploy/systemd/tidebox-ml.service`.

## Settings

| Variable | Default | What |
| --- | --- | --- |
| `TIDEBOX_ML_TOKEN` | (required, 24+ chars) | shared secret, sent by Tidebox as `Authorization: Bearer` |
| `TIDEBOX_ML_HOST` | `127.0.0.1` | address to listen on |
| `TIDEBOX_ML_PORT` | `8091` | port |
| `TIDEBOX_ML_MODELS_DIR` | `models` in the current folder | where model files live |
| `TIDEBOX_ML_BUNDLED_MODELS_DIR` | empty (Docker: `/opt/tidebox-ml/models`) | second place to look for model files, used when the first has none |
| `TIDEBOX_ML_MAX_UPLOAD_MB` | `25` | largest picture accepted |
| `TIDEBOX_ML_MAX_MEGAPIXELS` | `80` | largest picture decoded |

## API (v1)

- `GET /health`: `{"status": "ok"}`, no token.
- `GET /v1/info`: version, `api_version`, each task with its `state`
  (`available`, `missing_models`, `not_built`), phase and models, limits.
- `POST /v1/analyze`: multipart `image` (JPEG, PNG, WebP...) and `tasks`
  (comma list). Answers `{width, height, results, skipped}`; `skipped`
  maps each task that did not run to its state.

Errors are `{"code", "message"}`: `unauthorized` (401), `too_large` and
`too_many_pixels` (413), `unknown_task` and `unreadable` (422).

## Models

Set `TIDEBOX_ML_MODELS_DIR` to the folder that holds the model folders
(default: `models/` in the folder the service is started from, so start
it from `ml/` or set the variable). The `clip` task needs `clip-xlmr-b32/`, made by
`tools/export_clip.py`; see `docs/ml.md` in the Tidebox repository.

The `ocr` task needs nothing there: its models (PaddleOCR PP-OCRv6 small,
Apache 2.0, about 32 MB) are installed with the `rapidocr` package and
loaded from it by path, never downloaded. It uses about 150 MB of memory
and one to two seconds per picture on a home CPU.

`POST /v1/analyze` with `tasks=ocr` answers, under `results.ocr`:

```json
{
  "model": "rapidocr:PP-OCRv6-small",
  "lines": [{"text": "Totale da pagare: € 1.234,56", "score": 0.992, "box": [38, 316, 702, 58]}],
  "text": "Totale da pagare: € 1.234,56"
}
```

`box` is `[x, y, width, height]` in the pixels of the picture received
(after its EXIF rotation). Lines read with less than 0.6 confidence, or
with fewer than two letters and digits, are left out; at most 400 lines.

The `faces` task needs `faces/` in the models folder: YuNet 2023mar (MIT)
and SFace 2021dec (Apache 2.0) from the OpenCV Zoo, with their LICENSE
files. Download them, checked against pinned SHA-256 sums, with:

```sh
.venv/bin/tidebox-ml fetch-models          # into TIDEBOX_ML_MODELS_DIR
```

The Docker image does this while it is built. `tasks=faces` answers, under
`results.faces`:

```json
{
  "model": "yunet-2023mar+sface-2021dec",
  "faces": [{
    "box": [412, 188, 164, 210],
    "landmarks": [[462, 268], [531, 266], [498, 305], [468, 342], [527, 340]],
    "score": 0.93,
    "sharpness": 318.4,
    "vector": [0.021, -0.113, "... 128 numbers, length 1"],
    "crop": "<160 px WebP, base64>"
  }]
}
```

Faces with a score below 0.8 or smaller than 40 px are left out; at most
40 per picture.
