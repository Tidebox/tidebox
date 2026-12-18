"""The HTTP API (v1).

GET  /health          liveness, no token: {"status": "ok"}
GET  /v1/info         token: version, tasks and their state, limits
POST /v1/analyze      token: multipart "image" + "tasks" (comma list);
                      answers {width, height, results: {task: ...},
                      skipped: {task: reason}}
POST /v1/text-embed   token: JSON {"text"}; answers {model, vector} in
                      the same space as the "clip" image vectors

Errors are {"code", "message"}, like Tidebox's own API.
"""

from __future__ import annotations

import asyncio
import hmac
import io
import time
import warnings

from fastapi import FastAPI, File, Form, Request, UploadFile
from fastapi.responses import JSONResponse
from PIL import Image, ImageOps

from . import API_VERSION, __version__
from .config import Settings
from .tasks import build_tasks


def error(status: int, code: str, message: str) -> JSONResponse:
    return JSONResponse(status_code=status, content={"code": code, "message": message})


def create_app(settings: Settings) -> FastAPI:
    app = FastAPI(title="tidebox-ml", version=__version__, docs_url=None, redoc_url=None, openapi_url=None)
    started = time.time()
    tasks_by_key, clip = build_tasks(settings.models_dir, settings.bundled_models_dir)

    Image.MAX_IMAGE_PIXELS = settings.max_pixels
    # A picture over the limit must fail, not just warn.
    warnings.simplefilter("error", Image.DecompressionBombWarning)

    @app.middleware("http")
    async def authenticate(request: Request, call_next):
        if request.url.path != "/health":
            header = request.headers.get("authorization", "")
            given = header[7:] if header.lower().startswith("bearer ") else ""

            if not hmac.compare_digest(given.encode(), settings.token.encode()):
                return error(401, "unauthorized", "Missing or wrong token.")

        return await call_next(request)

    @app.get("/health")
    def health():
        return {"status": "ok"}

    @app.get("/v1/info")
    def info():
        return {
            "service": "tidebox-ml",
            "version": __version__,
            "api_version": API_VERSION,
            "uptime_seconds": int(time.time() - started),
            "tasks": [
                {
                    "key": task.key,
                    "state": task.state(),
                    "phase": task.phase,
                    "summary": task.summary,
                    "models": task.models,
                }
                for task in tasks_by_key.values()
            ],
            "limits": {
                "max_upload_bytes": settings.max_upload_bytes,
                "max_pixels": settings.max_pixels,
            },
        }

    @app.post("/v1/analyze")
    async def analyze(image: UploadFile = File(...), tasks: str = Form("")):
        wanted = [t.strip() for t in tasks.split(",") if t.strip()]
        unknown = [t for t in wanted if t not in tasks_by_key]

        if unknown:
            return error(422, "unknown_task", "Unknown task: " + ", ".join(unknown))

        data = await image.read(settings.max_upload_bytes + 1)

        if len(data) > settings.max_upload_bytes:
            return error(413, "too_large", "The picture is larger than the service accepts.")

        try:
            picture = Image.open(io.BytesIO(data))
            picture = ImageOps.exif_transpose(picture)
            picture.load()
            picture = picture.convert("RGB")
        except (Image.DecompressionBombError, Image.DecompressionBombWarning):
            return error(413, "too_many_pixels", "The picture has more pixels than the service decodes.")
        except Exception:
            return error(422, "unreadable", "The picture could not be decoded.")

        results: dict[str, object] = {}
        skipped: dict[str, str] = {}

        for key in wanted:
            task = tasks_by_key[key]
            state = task.state()

            if state != "available" or task.run is None:
                skipped[key] = state
                continue

            # Off the event loop: /health keeps answering during a long run.
            results[key] = await asyncio.to_thread(task.run, picture)

        return {
            "width": picture.width,
            "height": picture.height,
            "results": results,
            "skipped": skipped,
        }

    @app.post("/v1/text-embed")
    async def text_embed(request: Request):
        try:
            body = await request.json()
            text = str(body.get("text", "")).strip()
        except Exception:
            return error(422, "invalid", "Send JSON {\"text\": \"...\"}.")

        if text == "" or len(text) > 500:
            return error(422, "invalid", "The text must be 1 to 500 characters.")

        if tasks_by_key["clip"].state() != "available":
            return error(409, "unavailable", "The clip task is not available in this service.")

        return await asyncio.to_thread(clip.embed_text, text)

    return app
