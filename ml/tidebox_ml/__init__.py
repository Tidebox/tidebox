"""tidebox-ml: the optional machine-learning service of Tidebox.

A small, stateless HTTP service. Tidebox sends it a picture (the 2048 px
preview it already made, never an untrusted original when it can avoid
it) and the tasks it wants; the service answers with numbers (embeddings,
boxes, text). It never touches Tidebox's database or files.

See ml/README.md and docs/ml.md.
"""

__version__ = "0.4.0"

# Version of the HTTP contract (/v1/...). Bumped only for incompatible changes.
API_VERSION = 1
