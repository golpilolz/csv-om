# Configuration

Every option is optional; these are the defaults:

```yaml
# config/packages/golpilolz_csv_om.yaml
golpilolz_csv_om:
  # Directory holding the CSV files. Entity "file" options are relative to it.
  # It must exist: a missing directory is reported as an error, not as empty tables.
  directory: '%kernel.project_dir%/csv'
  # Default field delimiter and enclosure (one character each), overridable per entity.
  delimiter: ','
  enclosure: '"'
  # Memory budget of one loaded file, in cells (rows x mapped columns, ~200 bytes each, so ~50 MB by default).
  # Within it, a file is read once and the cells of its mapped columns are kept for the request. Above it, only the
  # byte offset of each row is kept and rows are read back from the file when needed (several reads of a big file,
  # little memory). 0 never keeps cells.
  max_cached_cells: 250000
  # Id of a PSR-6 cache pool service (e.g. cache.app) keeping the scan of each file across requests: ids, row
  # offsets and mapped cells, keyed by the file's content hash (and the entity's mapping), so an unchanged file is
  # not parsed again; it is only hashed (a few ms for 10 MB). Only files within max_cached_cells are cached.
  # A changed file, or a changed mapping, simply misses; old entries are left to the pool's own expiry.
  cache: ~
```

