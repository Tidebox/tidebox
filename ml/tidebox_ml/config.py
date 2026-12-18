"""Settings, read once from the environment (TIDEBOX_ML_*)."""

from __future__ import annotations

import os
from dataclasses import dataclass
from pathlib import Path


@dataclass(frozen=True)
class Settings:
    # Shared secret: Tidebox sends it as "Authorization: Bearer <token>".
    token: str
    host: str
    port: int
    # Where model files live (fetched once, never at request time).
    models_dir: Path
    # Models shipped inside the Docker image, used when models_dir lacks
    # them (None outside the image).
    bundled_models_dir: Path | None
    # Largest upload accepted, in bytes.
    max_upload_bytes: int
    # Largest picture decoded, in pixels (guards against decompression bombs).
    max_pixels: int

    @staticmethod
    def from_env() -> "Settings":
        token = os.environ.get("TIDEBOX_ML_TOKEN", "").strip()

        if len(token) < 24:
            raise SystemExit(
                "TIDEBOX_ML_TOKEN must be set to a random secret of at least 24 characters "
                "(the same value as TIDEBOX_ML_TOKEN in Tidebox's .env)."
            )

        return Settings(
            token=token,
            host=os.environ.get("TIDEBOX_ML_HOST", "127.0.0.1"),
            port=int(os.environ.get("TIDEBOX_ML_PORT", "8091")),
            # Default: models/ in the folder the service is started from
            # (ml/ in the setup steps), which also works once installed.
            models_dir=Path(os.environ.get("TIDEBOX_ML_MODELS_DIR", "models")).resolve(),
            bundled_models_dir=(
                Path(os.environ["TIDEBOX_ML_BUNDLED_MODELS_DIR"]).resolve()
                if os.environ.get("TIDEBOX_ML_BUNDLED_MODELS_DIR", "").strip()
                else None
            ),
            max_upload_bytes=int(os.environ.get("TIDEBOX_ML_MAX_UPLOAD_MB", "25")) * 1024 * 1024,
            max_pixels=int(os.environ.get("TIDEBOX_ML_MAX_MEGAPIXELS", "80")) * 1_000_000,
        )
