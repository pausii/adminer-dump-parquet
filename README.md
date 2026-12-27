# Adminer Dump Parquet

Export tables and SQL query results from Adminer to Apache Parquet. A single
export produces a `.parquet` file. Multi-table exports produce a ZIP archive
with one Parquet file per table.

![Adminer Export with Parquet selected for four sample tables](screenshots/export-parquet.png)

## Installation

Use a supported PHP release compatible with the locked dependencies. Enable
`bcmath`, `gmp`, `zip` and `zlib` in the PHP runtime serving Adminer.

1. Run `composer install --no-dev` in this repository.
2. Copy `adminer-plugins/dump-parquet.php` into your Adminer installation's
   `adminer-plugins/` directory.
3. Place the generated `vendor/` directory next to `adminer.php`. If Adminer
   already uses Composer, run `composer require codename/parquet:^0.7.5` in
   that project instead of replacing its existing `vendor/` directory.
4. Open Adminer, select **Export**, include data, and choose **Parquet**.
   Adminer 6.1.2 discovers the plugin automatically.

```text
adminer.php
adminer-plugins/
    dump-parquet.php
vendor/
    autoload.php
```

If the format is missing, check the PHP extensions in the web server and
verify that the Composer autoloader is readable.

## Data and storage

- With table metadata, unsigned BIGINT values are exported as strings.
  DECIMAL columns with positive scale and precision up to 18 on 64-bit PHP
  use native decimals. Other decimal definitions fall back to strings.
- TINYINT(1) stays numeric. Adminer's converted BIT values stay as bit strings.
  BLOB and binary columns use Parquet binary when identified by the driver.
- SQL results without table metadata generally use strings. Give each result
  column a unique alias.
- Exports use temporary disk space. Keep the PHP temporary directory private
  and allow room for both table files and the final ZIP. Discard downloads
  reporting an export failure.

## Tests

The regression suite uses PHP CLI with PDO SQLite, Python and PyArrow.
Run these commands from the repository root.

```sh
composer install
python -m pip install pyarrow
python tests/parquet_roundtrip.py
```

The suite exercises synthetic data through Adminer test doubles. It covers
numeric precision, binary and null values, empty results, 10,001 rows, ZIP
contents and failure paths. It does not exercise a live Adminer login or
MySQL server.

## License

Copyright (c) 2026 Ahmad Pausi. Released under the [MIT License](LICENSE).
