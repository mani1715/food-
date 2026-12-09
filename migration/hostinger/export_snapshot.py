"""Build a private MariaDB staging import from a consistent Postgres snapshot."""
import argparse
import hashlib
import os
from pathlib import Path
import tempfile

import psycopg2
from psycopg2 import sql
from psycopg2.extensions import parse_dsn


PROJECT = "akublyjmyrcoeemuxugr"
TARGET = "u940862506_aishustg"


def source_tables(cur):
    cur.execute("""
        SELECT c.relname FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
        WHERE n.nspname='public' AND c.relkind IN ('r','p') AND NOT c.relispartition
        ORDER BY c.relname
    """)
    tables = [("public", row[0], sql.SQL("*")) for row in cur.fetchall()]
    if not {"orders", "order_items", "profiles", "payments"} <= {t[1] for t in tables}:
        raise ValueError("Expected source checkout tables are missing")
    # Preserve account ownership without copying passwords, provider tokens or sessions.
    tables.extend([
        ("auth", "users", sql.SQL("id,email,phone,email_confirmed_at,phone_confirmed_at,created_at")),
        ("auth", "identities", sql.SQL("id,user_id,provider,provider_id,created_at")),
        ("storage", "buckets", sql.SQL("id,name,public")),
        ("storage", "objects", sql.SQL("id,bucket_id,name,metadata,created_at,updated_at")),
    ])
    return tables


def write_import(conn, out):
    # Fully qualify every write. CREATE without IF NOT EXISTS prevents accidental replay.
    records = f"`{TARGET}`.`migration_rows`"
    manifest = f"`{TARGET}`.`migration_manifest`"
    out.write(f"CREATE TABLE {manifest} (source_table VARBINARY(512) PRIMARY KEY, "
              "expected_rows BIGINT UNSIGNED NOT NULL) ENGINE=InnoDB;\n")
    out.write(f"CREATE TABLE {records} (source_table VARBINARY(512) NOT NULL, "
              "row_no BIGINT UNSIGNED NOT NULL, payload LONGBLOB NOT NULL, "
              "sha256 BINARY(32) NOT NULL, PRIMARY KEY(source_table,row_no)) ENGINE=InnoDB;\n"
              "START TRANSACTION;\n")
    with conn.cursor() as cur:
        tables = source_tables(cur)
    for i, (schema, table, fields) in enumerate(tables):
        label = (schema + "." + table).encode().hex()
        query = sql.SQL("SELECT row_to_json(s)::text FROM (SELECT {} FROM {}.{}) s").format(
            fields, sql.Identifier(schema), sql.Identifier(table))
        count = 0
        with conn.cursor(name=f"export_{i}") as rows:
            rows.itersize = 250
            rows.execute(query)
            for count, (value,) in enumerate(rows, 1):
                payload = value.encode("utf-8")
                digest = hashlib.sha256(payload).hexdigest()
                out.write(f"INSERT INTO {records} VALUES (X'{label}',{count},"
                          f"X'{payload.hex()}',X'{digest}');\n")
        out.write(f"INSERT INTO {manifest} VALUES (X'{label}',{count});\n")
    out.write("COMMIT;\n")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("output", type=Path, help="New SQL file in a private folder outside the repo")
    args = parser.parse_args()
    output = args.output.resolve()
    if output.is_relative_to(Path(__file__).resolve().parents[2]) or output.exists():
        parser.error("Choose a new file outside the workspace")
    dsn = os.environ["AISHU_SOURCE_DSN"]
    opts = parse_dsn(dsn)
    host = opts.get("host", "")
    if not (host == f"db.{PROJECT}.supabase.co" or
            (host.endswith(".pooler.supabase.com") and opts.get("user", "").endswith("." + PROJECT))):
        parser.error("Supply a DSN for the Aishu production project")
    tmp = None
    try:
        with psycopg2.connect(dsn, sslmode="verify-full", connect_timeout=10) as conn:
            conn.set_session(readonly=True, isolation_level="REPEATABLE READ")
            with conn.cursor() as cur:
                cur.execute("SET LOCAL row_security=off")  # restricted reads must fail, not silently omit rows
            with tempfile.NamedTemporaryFile(mode="w", encoding="ascii", dir=output.parent,
                                             delete=False) as out:
                tmp = Path(out.name)
                write_import(conn, out)
        os.link(tmp, output)  # publish only a complete file, without overwriting
    finally:
        if tmp is not None:
            tmp.unlink(missing_ok=True)


if __name__ == "__main__":
    main()
