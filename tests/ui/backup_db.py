"""C02/C01: python3 tests/ui/backup_db.py (POSIX, PHP 8).
Optional --restore: set DB_PORT to a disposable loopback MariaDB port (not 3306)
with passwordless test root and mariadb + mysqldump in PATH. No project config,
backup directory or existing schema is used.
"""
import gzip
import hashlib
import os
from pathlib import Path
import secrets
import shutil
import subprocess as sp
import sys
import tempfile
import time
import unittest

ROOT = Path(__file__).resolve().parents[2]
RESTORE = '--restore' in sys.argv
if RESTORE:
    sys.argv.remove('--restore')

# PHP 8 lets tests substitute disabled built-ins in a child process only.
# Return false at close even though all earlier writes appeared successful.
FAULTS = r'''<?php
function gmdate(...$args) { return '20261217_010203'; }
if (!function_exists('random_bytes')) {
    function random_bytes($n) { return str_repeat("a", $n); }
}
if (!function_exists('fwrite')) {
    function fwrite($h, $data) {
        return fputs($h, $h === STDERR ? $data : substr($data, 1));
    }
}
if (!function_exists('gzwrite')) {
    function gzwrite($h, $data) { return strlen($data) - 1; }
}
if (!function_exists('gzclose')) {
    function gzclose($h) { return false; }
}
if (!function_exists('fclose')) {
    function fclose($h) {
        $meta = stream_get_meta_data($h);
        if (!str_ends_with($meta['uri'] ?? '', '.part') || str_starts_with($meta['mode'], 'r')) {
            return !str_starts_with($meta['mode'], 'w');
        }
        if (getenv('FAULT') === 'truncate') {
            fflush($h);
            return ftruncate($h, max(1, ftell($h)-4));
        }
        return false;
    }
}
'''
FAKE = r'''#!/usr/bin/env python3
import os, sys, time
from pathlib import Path
label = os.environ['LABEL']
if label:
    Path(label+'.ready').touch()
    for _ in range(1000):
        if Path(label+'.go').exists(): break
        time.sleep(.005)
    else: sys.exit(32)
if os.environ['FAULT'] != 'empty':
    sys.stdout.buffer.write((label or 'X').encode()*131073)
if os.environ['FAULT'] == 'dump':
    if not label: print('test-secret-from-stderr', file=sys.stderr)
    sys.exit(7)
'''


@unittest.skipUnless(os.name == 'posix', 'requires POSIX fake mysqldump on PATH')
class Backup(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.path = Path(tmp.name)
        for name in ('api/core/bootstrap.php', 'api/core/config.php', 'tools/backup-db.php'):
            dest = self.path / name
            dest.parent.mkdir(exist_ok=True, parents=True)
            shutil.copyfile(ROOT / name, dest)
        self.out = self.path / 'storage/backups'
        self.out.mkdir(parents=True)
        (self.path / 'faults.php').write_text(FAULTS)
        fake = self.path / 'mysqldump'
        fake.write_text(FAKE)
        fake.chmod(0o700)
        self.env = dict(os.environ, DB_HOST='127.0.0.1', DB_PORT='1', DB_NAME='fixture',
                        DB_USER='synthetic', DB_PASSWORD='test-secret-from-stderr',
                        PATH=str(self.path) + os.pathsep + os.environ['PATH'], HOME=tmp.name)

    def run_dump(self, plain, fault='', label='', restore=False):
        cmd = ['php']
        disabled = ['gzopen', 'deflate_init'] if plain else []
        if not restore:
            disabled += ['gmdate']
            if fault == 'write':
                disabled += ['fwrite', 'gzwrite']
            elif fault in ('close', 'truncate'):
                disabled += ['fclose', 'gzclose']
            elif fault in ('publish', 'exclusive'):
                disabled += ['random_bytes']
            cmd += ['-d', 'auto_prepend_file=faults.php']
        cmd += ['-d', 'disable_functions='+','.join(disabled), 'tools/backup-db.php']
        p = sp.Popen(cmd, cwd=self.path, env=dict(self.env, LABEL=label, FAULT=fault),
                     stdout=sp.PIPE, stderr=sp.PIPE, text=True)
        self.addCleanup(self.stop, p)
        return p

    @staticmethod
    def stop(p):
        if p.poll() is None:
            p.kill()
            p.communicate()

    def finish(self, p, error=''):
        stdout, stderr = p.communicate(timeout=12)
        if error:
            self.assertNotEqual(p.returncode, 0, stdout)
            self.assertNotIn('Backup created', stdout)
            self.assertIn(error, stderr.lower())
            self.assertNotIn('test-secret-from-stderr', stdout+stderr)
        else:
            self.assertEqual(p.returncode, 0, stdout+stderr)
            self.assertIn('Backup created', stdout)

    def concurrent(self, first, fail):
        waiting = {k: self.run_dump(True, 'dump' if fail and k == 'B' else '', k)
                   for k in ('A', 'B')}
        for _ in range(500):
            if len(list(self.path.glob('*.ready'))) == 2:
                break
            time.sleep(.01)
        else:
            self.fail('Two fake dump workers did not start')
        before = None
        for k in (first, 'B' if first == 'A' else 'A'):
            (self.path / (k+'.go')).touch()
            self.finish(waiting[k], 'mysqldump' if fail and k == 'B' else '')
            if k == 'A':
                before = {f: hashlib.sha256(f.read_bytes()).digest() for f in self.out.glob('*.sql')
                          if f.read_bytes() == b'A'*131073}
                self.assertEqual(len(before), 1)
        for filename, checksum in before.items():
            self.assertEqual(hashlib.sha256(filename.read_bytes()).digest(), checksum)
        files = list(self.out.iterdir())
        self.assertTrue(all(f.name.startswith('fixture_20261217_010203_') and f.suffix == '.sql' for f in files))
        self.assertEqual(sorted(f.read_bytes() for f in files),
                         [b'A'*131073] + ([] if fail else [b'B'*131073]))

    def test_both_succeed(self):
        self.concurrent('A', False)

    def test_both_succeed_reverse(self):
        self.concurrent('B', False)

    def test_late_failure(self):
        self.concurrent('A', True)

    def test_early_failure(self):
        self.concurrent('B', True)

    def test_failure_keeps_expired_backups(self):
        old = self.out / 'old.sql'
        for plain in (True, False):
            ext = '.sql' if plain else '.sql.gz'
            target = self.out / ('fixture_20261217_010203_'+'61'*12+ext)
            for fault, message in [('write', 'writ'), ('close', 'clos'), ('empty', 'empty'),
                                   ('dump', 'mysqldump'), ('truncate', 'verif'),
                                   ('publish', 'publish'), ('exclusive', 'creat')]:
                with self.subTest(plain=plain, fault=fault):
                    for f in self.out.iterdir():
                        f.unlink()
                    old.write_bytes(b'previous')
                    os.utime(old, (1, 1))
                    if fault == 'publish':
                        target.write_bytes(b'untouched')
                    if fault == 'exclusive':
                        Path(str(target)+'.part').write_bytes(b'other job')
                    before = {f: f.read_bytes() for f in self.out.iterdir()}
                    self.finish(self.run_dump(plain, fault), message)
                    self.assertEqual({f: f.read_bytes() for f in self.out.iterdir()}, before)
                    self.assertEqual(old.read_bytes(), b'previous')

    def test_prune_only_completed_files_after_success(self):
        for name in ['old.sql', 'old.sql.gz', 'old.sql.gz.part']:
            f = self.out / name
            f.write_bytes(b'old')
            os.utime(f, (1, 1))
        self.finish(self.run_dump(False))
        self.assertEqual((self.out / 'old.sql.gz.part').read_bytes(), b'old')
        self.assertEqual(len(list(self.out.iterdir())), 2)
        self.assertEqual(gzip.decompress(next(self.out.glob('fixture*.sql.gz')).read_bytes()), b'X'*131073)

    @unittest.skipUnless(RESTORE, 'use --restore on an isolated test MariaDB')
    def test_restore(self):
        port = int(os.environ['DB_PORT'])
        self.assertTrue(1024 < port <= 65535 and port != 3306)
        self.env.update(DB_PORT=str(port), DB_USER='root', DB_PASSWORD='', PATH=os.environ['PATH'])
        def sql(query, db=None):
            cmd = ['mariadb', '--no-defaults', '-h127.0.0.1', '-P'+str(port), '-uroot',
                   '--batch', '--skip-column-names', '--default-character-set=utf8mb4']
            return sp.check_output(cmd + ([db] if db else []),
                                   input=query.encode() if isinstance(query, str) else query)
        def create():
            name = 'sz_restore_' + secrets.token_hex(8)
            sql(f'CREATE DATABASE {name} CHARACTER SET utf8mb4')
            self.addCleanup(sql, f'DROP DATABASE {name}')
            return name
        source = self.env['DB_NAME'] = create()
        sql("CREATE TABLE sizes(id INT PRIMARY KEY, label VARCHAR(50));"
            "INSERT INTO sizes VALUES(1,'Giày thử'),(2,'Áo');"
            "CREATE TABLE stock(id INT PRIMARY KEY, qty INT);INSERT INTO stock VALUES(1,8);", source)
        check = ('SHOW TABLES; SELECT COUNT(*) FROM sizes; SELECT COUNT(*) FROM stock;'
                 'SELECT * FROM sizes ORDER BY id; SELECT * FROM stock ORDER BY id;')
        expected = sql(check, source)
        for plain in (True, False):
            self.finish(self.run_dump(plain, restore=True))
            data = next(self.out.glob('*.sql' if plain else '*.sql.gz')).read_bytes()
            dest = create()
            sql(data if plain else gzip.decompress(data), dest)
            self.assertEqual(sql(check, dest), expected)


if __name__ == '__main__':
    unittest.main(verbosity=2)
