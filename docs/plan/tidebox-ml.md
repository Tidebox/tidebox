# tidebox-ml: plan

Status: approved 2026-12-12. **P0 done** (2026-12-12): `file_fingerprints`,
`App\Services\Duplicates\*`, `tidebox:fingerprints`, the tiered
Duplicates page. **P1 done** (2026-12-12): `ml/` service skeleton,
`App\Services\Ml\*`, `ml_analyses` and `ml_settings`, `tidebox:ml-scan`,
Settings > Intelligence, doctor checks (`docs/ml.md`). Two changes from the
text below: photos go to the service from a scheduled command running in
the background, not from a queue `ml` (no worker to reconfigure on any
host); the pgvector extension is created with the first table that needs
it, in P2 (the doctor already reports whether it is installed). **P2 done**
(2026-12-12): CLIP (OpenCLIP xlm-roberta-base-ViT-B-32, LAION-5B, MIT,
exported to ONNX by `ml/tools/export_clip.py`), `ml_embeddings`, search by
content (gallery, file search, API), "Similar shots" in Duplicates. Change
from the text below: vectors are scanned in PHP, pgvector is not used (not
needed at personal-library scale; it can come back if libraries grow).
**P3 done** (2026-12-15): OCR with RapidOCR and the PP-OCRv6 small
models shipped in its package (not a separate model download), `ml_texts`,
file search over the text (web and API), "Text in the picture" in the
details panel, `GET /api/v1/files/{id}/text`. Left for later from the P3
line below: scanned PDFs and scans matched to documents in Duplicates.
**P5 done** (2026-12-18): `file_quality` (sharpness and exposure),
quality in the "keep this one" advice, a Bursts tab with one-step cleanup
to the trash, "keep them all" (`duplicate_dismissals`). Changes from the
text below: quality is measured in PHP with ffmpeg by
`tidebox:fingerprints`, not by the service, so it works without it; bursts
use capture time plus the perceptual hash (CLIP only when present), not
CLIP alone; eyes closed is left out (needs P4 face landmarks and an
eye-state model with a clean licence). The thresholds were set on test
pictures and may need tuning on a real library.
**P4 done** (2026-12-18): faces found by the service (YuNet + SFace,
`tidebox-ml fetch-models`), grouped in Tidebox as photos are analysed,
Photos > People with naming, merge, move faces (split), hide, cover face,
photos of a person; off until switched on. Changes from the text below:
the tables are `ml_faces` and `ml_people` (no `merged_into`: a merge moves
the faces and deletes the other person), vectors are stored as text like
`ml_embeddings`, and grouping is online (each face joins the closest
average face at cosine 0.5) rather than a batch clustering run. Left for
later: People in the mobile API (`ml_people`), search by person, eyes
closed.

## 1. Why

Tidebox aims to be a free, open-source, self-installable alternative to
Nextcloud and Seafile, and later a small suite (Tide Photos, Tide Docs,
Tide Sheets...). Several features people expect from such a suite need
machine learning:

- duplicates that are not byte-identical (resized, recompressed or converted
  photos, bursts of near-identical shots, the same document saved twice);
- photo search by content ("spiaggia", "cane", "tramonto a Roma");
- people: faces found, grouped, named;
- text inside images (screenshots, scans, receipts) searchable and usable to
  match documents.

The duplicates page is the first user, but the service is built once for
the whole ecosystem.

## 2. Principles

1. **Optional.** Tidebox without the service works exactly as today. The
   service turns features on; when it is missing, stopped or slow, pages hide
   or degrade those features and nothing fails. Same rule as ffmpeg/pdftoppm.
2. **Self-hosted on modest hardware.** CPU only (no GPU required), runs on a
   home server with 4 GB of RAM to spare. A GPU, if present, is used through
   ONNX Runtime execution providers, never required.
3. **Freely redistributable.** Only code and model weights whose licences
   allow anyone to install, use and redistribute them, commercial use
   included. No "non-commercial research only" weights, even if they are
   more accurate. Every model's licence and source is listed in the service
   and in this file.
4. **Private by design.** No call leaves the server. Models are downloaded
   once (pinned URLs and SHA-256) or shipped in the image; an offline install
   path exists.
5. **Shared.** One analysis per file, many consumers: duplicates, search,
   people, and later the other suite apps through the same tables and API.
6. **Additive.** New tables and capability flags only; the mobile API stays
   compatible (`docs/mobile-api.md` rules).

## 3. Architecture

```
 Laravel app ──(queue "ml")──> MlClient ──HTTP + token──> tidebox-ml (Python)
     │                                                       │
     └── PostgreSQL + pgvector  <── results (vectors, faces,  ┘
                                    text, hashes) written by the app
```

- **tidebox-ml**: a small Python service (FastAPI + ONNX Runtime + OpenCV),
  stateless. It receives an image (the existing 2048 px WebP preview, never
  the original: smaller, already decoded safely by our ThumbnailGenerator)
  and returns numbers: embeddings, face boxes with embeddings, OCR text,
  quality scores. It never touches the database or the blob store.
- **Endpoints** (v1, JSON): `GET /health`, `GET /models` (name, version,
  licence, dimensions), `POST /v1/analyze` with the image and the list of
  tasks wanted (`clip`, `faces`, `ocr`, `quality`), `POST /v1/text-embed`
  (a search query to a CLIP vector). Auth: shared token in a header.
  Bound to localhost / the Docker network only.
- **Laravel side**:
  - `app/Services/Ml/MlClient` (timeouts, circuit breaker: after repeated
    failures it backs off and the features report "unavailable");
  - job `AnalyzeMedia` on a new queue **`ml`** (after `default,thumbs`),
    batched, resumable, with `nice` on Linux; a nightly window option;
  - `tidebox:ml-scan` (backfill, `--force`, `--task=clip|faces|ocr`),
    `tidebox:doctor` checks the service;
  - config `TIDEBOX_ML_URL` (empty = disabled), `TIDEBOX_ML_TOKEN`,
    `TIDEBOX_ML_TASKS`, `TIDEBOX_ML_CONCURRENCY`; all in `.env.example`.
- **Storage**: **pgvector** (PostgreSQL licence) in the existing database,
  HNSW indexes for nearest-neighbour search. SQLite branch (development
  only): vectors as blobs, brute-force similarity in PHP.
- **Deployment**: a Docker image `tidebox-ml` for the DEV stack, and for the
  bare-metal production layout a systemd unit running from a venv
  (`deploy/`). Models in a volume or directory, fetched by
  `tidebox-ml fetch-models` with pinned checksums.
- **Mobile API**: capability flags (`ml_search`, `ml_people`,
  `ml_duplicates`) so the Android app shows the features only when the
  server has them.

### Data model (new tables)

| Table | What |
| --- | --- |
| `file_fingerprints` (P0, built) | dHash + pHash + 32x32 grey picture of a photo, five frame hashes of a video, normalised text hash of a PDF/DOCX; no service needed |
| `file_embeddings` | file, model, vector (pgvector), created_at; one row per model |
| `file_faces` | file, box, landmarks, quality, embedding, `person_id` nullable |
| `people` | name, cover face, hidden flag, merged_into |
| `file_texts` | file, source (`ocr`, `pdf`, `docx`), text, language, search vector |
| `file_quality` | sharpness, exposure, resolution score: picks "the best copy" |
| `ml_analyses` | per file and task: state, model version, error, attempts (drives backfill and re-analysis after a model change) |

Rows are deleted with the file (cascade) and rebuilt when its content
changes (the `file_changes` triggers already tell us).

## 4. Models (licences checked 2026-12-12)

| Task | Model | Licence | Notes |
| --- | --- | --- | --- |
| Image/text embeddings, multilingual | OpenCLIP ViT-B/32 + XLM-RoBERTa base, LAION-5B | MIT | understands Italian queries; needs our own ONNX export |
| Image embeddings, small fallback | OpenCLIP ViT-B/32 LAION-2B | MIT | English queries only |
| Face detection | OpenCV Zoo YuNet 2023mar | MIT (confirmed 2026-12-18 in its LICENSE file) | very small, CPU-fast |
| Face recognition | OpenCV Zoo SFace | Apache 2.0 | less accurate than ArcFace, but free to redistribute |
| OCR | RapidOCR (PP-OCR ONNX models) | Apache 2.0 (keep Baidu notices) | Latin languages included |
| OCR, alternative | Tesseract | Apache 2.0 | if RapidOCR does poorly on Italian text |

**Excluded**: InsightFace packs (`buffalo_l`, `antelopev2`), the usual
choice of other photo apps, because their weights are for non-commercial
research only.

## 5. Duplicates, redesigned

The page groups files in tiers, from certain to "worth a look":

| Tier | How | Service needed |
| --- | --- | --- |
| Identical | SHA-256 (today) | no |
| Same photo, different file | perceptual hash, Hamming distance ≤ ~6/64, across formats and sizes | no |
| Similar shots (bursts) | CLIP cosine ≥ ~0.95 and taken within a short time window | yes |
| Same video | keyframe hash sequence (ffmpeg) | no |
| Same document | normalised text hash, then MinHash/Jaccard for near-identical versions | no (PDF/DOCX), yes for scans (OCR) |

Each group suggests **the copy to keep**: highest resolution, sharpest
(`file_quality`), original format over a messaging-app re-encode, has
EXIF/GPS, not named "Copia di...", oldest path in a "real" folder. Every
choice can be overridden; discarded copies go to the trash as today. The
UI (mockups first) gets tier tabs, side-by-side compare with zoom, and the
reasons behind the suggestion.

## 6. Phases

Each phase ends with something the owner can use, and passes the checks in
CLAUDE.md (types, build, route:list, scratch sqlite migrations, browser).

| # | Phase | Delivers |
| --- | --- | --- |
| P0 | Duplicates page redesign + perceptual hashes in PHP (images, video keyframes) + PDF/DOCX text match | near-duplicates without any new service |
| P1 | tidebox-ml skeleton: service, Docker + systemd, token, health, `MlClient`, queue `ml`, `ml_analyses`, pgvector migration, Settings > Intelligence (on/off per task, status, backlog, re-analyse) | the plumbing, visible state |
| P2 | CLIP embeddings | similar shots in Duplicates; search photos by content (web + API flag) |
| P3 | OCR | text in images searchable; scans/screenshots matched to documents |
| P4 | Faces | People page: clusters, naming, merge/split, hide; photos of a person; opt-in setting |
| P5 | Quality scores and tuning | better "keep this one" picks, burst cleanup assistant |

Later, outside this plan: the same service for Tide Docs (semantic search
over documents) and the other suite apps.

## 7. Resources (estimates, to verify in P1)

- RAM: about 1-1.5 GB with CLIP + faces + OCR loaded; models load lazily
  and unload when idle.
- Disk: about 1 GB of models.
- Speed on a home CPU: order of a few photos per second for CLIP, slower
  with OCR and faces; a 50,000-photo library is a first-night backfill,
  then only new files.

## 8. Open questions for Francesco

1. ~~Licence~~: decided 2026-12-12, **AGPL-3.0-or-later** (`LICENSE`), the
   service included.
2. ~~Where the service lives~~: decided 2026-12-12, the folder `ml/` in this
   repository (one version number, one pipeline); it can move out later.
3. **Faces**: on by default, or opt-in in Settings?
4. Start with **P0** (no new service) while P1 is reviewed, or go straight
   to P1?
