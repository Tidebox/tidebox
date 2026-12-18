"""Run the service: `python -m tidebox_ml` (or the `tidebox-ml` script).

`tidebox-ml fetch-models [folder]` downloads the model files that can be
downloaded (tidebox_ml/fetch.py) and exits.
"""

from __future__ import annotations

import sys


def main() -> None:
    if len(sys.argv) > 1 and sys.argv[1] == "fetch-models":
        from .fetch import main as fetch

        raise SystemExit(fetch(sys.argv[2:]))

    import uvicorn

    from .app import create_app
    from .config import Settings

    settings = Settings.from_env()
    uvicorn.run(
        create_app(settings),
        host=settings.host,
        port=settings.port,
        # One process: the models are loaded once and the host is small.
        workers=1,
        access_log=False,
        server_header=False,
    )


if __name__ == "__main__":
    main()
