#!/usr/bin/env python3
"""SQLite helper for maktabah-backup. Run as the database owner (ubuntu), never as root,
so SQLite never creates -wal/-shm files the web app cannot open.

  hold <db>        Pin a read snapshot in which the main database file is complete
                   (WAL fully checkpointed), print "READY <size> <mtime_ns>" and keep
                   the snapshot until stdin closes. While it is held, SQLite cannot
                   checkpoint into the main file, so the file stays byte-for-byte
                   constant and can be read by restic; the app keeps reading and
                   writing through the WAL.
  copy <src> <dst> Consistent online copy with the SQLite backup API (small files).
"""
import os
import sqlite3
import sys
import time


def fail(msg):
    print(f"FAIL {msg}", flush=True)
    sys.exit(1)


def hold(db, attempts=60):
    # Any -wal/-shm files SQLite creates here belong to this (owner) user, so the app can use them.
    uri = f"file:{db}?mode=ro"
    reader = sqlite3.connect(uri, uri=True, isolation_level=None, timeout=30)
    # a checkpoint writes into the main file, which a mode=ro handle cannot do;
    # query_only still forbids any change to the data itself
    ckpt = sqlite3.connect(f"file:{db}", uri=True, isolation_level=None, timeout=30)
    ckpt.execute("PRAGMA query_only=ON")
    if reader.execute("PRAGMA journal_mode").fetchone()[0] != "wal":
        fail("database is not in WAL mode")
    for i in range(attempts):
        # PASSIVE never waits for or blocks the application's readers and writers
        ckpt.execute("PRAGMA wal_checkpoint(PASSIVE)").fetchone()
        reader.execute("BEGIN")
        reader.execute("SELECT count(*) FROM sqlite_master").fetchone()  # snapshot starts here
        busy, log, done = ckpt.execute("PRAGMA wal_checkpoint(PASSIVE)").fetchone()
        # Our reader caps backfill at its own snapshot, so log == done means the main
        # file already equals our snapshot and nothing can be written into it now.
        if busy == 0 and log == done:
            st = os.stat(db)
            ckpt.close()
            print(f"READY {st.st_size} {st.st_mtime_ns} attempt={i + 1}", flush=True)
            sys.stdin.read()  # hold until the caller closes our stdin
            reader.execute("ROLLBACK")
            reader.close()
            return
        reader.execute("ROLLBACK")
        time.sleep(min(1 + i, 10))
    fail(f"WAL never fully checkpointed after {attempts} attempts (heavy writes?)")


def copy(src, dst):
    s = sqlite3.connect(f"file:{src}?mode=ro", uri=True, timeout=30)
    tmp = dst + ".tmp"
    if os.path.exists(tmp):
        os.unlink(tmp)
    d = sqlite3.connect(tmp)
    s.backup(d, pages=4096, sleep=0.05)
    if d.execute("PRAGMA quick_check").fetchone()[0] != "ok":
        fail(f"quick_check failed for copy of {src}")
    d.execute("PRAGMA journal_mode=DELETE")
    d.close()
    s.close()
    os.replace(tmp, dst)
    print(f"COPIED {src}", flush=True)


if __name__ == "__main__":
    if len(sys.argv) == 3 and sys.argv[1] == "hold":
        hold(sys.argv[2])
    elif len(sys.argv) == 4 and sys.argv[1] == "copy":
        copy(sys.argv[2], sys.argv[3])
    else:
        print(__doc__, file=sys.stderr)
        sys.exit(2)
