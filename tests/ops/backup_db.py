"""C02/C01: python3 tests/ops/backup_db.py (POSIX, PHP 8).
Optional --restore: set DB_PORT to a disposable loopback MariaDB port (not 3306)
with passwordless test root and mariadb + mysqldump in PATH. No project config,
backup directory or existing schema is used.
"""
import gzip
import hashlib
import os
import re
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

    def managed_name(self, nonce, ext='.sql'):
        db = self.env['DB_NAME']
        prefix = re.sub(rb'[^A-Za-z0-9_.-]', b'_', db.encode()).decode()[:64] or 'database'
        tag = hashlib.sha256('\0'.join(self.env[k] for k in ('DB_HOST', 'DB_PORT', 'DB_NAME')).encode()).hexdigest()
        return f'{prefix}~sz2_{tag}_20261217_010203_{nonce}{ext}'

    def run_dump(self, plain, fault='', label='', restore=False, keep_days=None, **overrides):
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
        if keep_days is not None:
            cmd += [f'--keep-days={keep_days}']
        p = sp.Popen(cmd, cwd=self.path, env=dict(self.env, LABEL=label, FAULT=fault, **overrides),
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
        self.assertTrue(all(re.fullmatch(self.managed_name('[a-f0-9]{24}').replace('.', r'\.'), f.name) for f in files))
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
        old = self.out / self.managed_name('42'*12)
        for plain in (True, False):
            ext = '.sql' if plain else '.sql.gz'
            target = self.out / self.managed_name('61'*12, ext)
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
        old_plain = self.create_backup()
        old_gzip = self.create_backup(False)
        for old in (old_plain, old_gzip):
            os.utime(old, (1, 1))
        young = self.create_backup(keep_days=0)
        preserved = [self.out / 'old.sql', self.out / 'old.sql.gz',
                     self.out / 'fixture_20261217_010203_123456789012345678901234.sql',
                     Path(str(old_gzip)+'.part'),
                     self.out / self.managed_name('invalid'),
                     self.out / self.managed_name('ab'*12, '.sql.extra')]
        for path in preserved:
            path.write_bytes(b'old')
            os.utime(path, (1, 1))
        target = self.path / 'outside.sql'
        target.write_bytes(b'outside')
        os.utime(target, (1, 1))
        link = self.out / self.managed_name('bc'*12)
        link.symlink_to(target)
        os.utime(link, (1, 1), follow_symlinks=False)
        directory = self.out / self.managed_name('cd'*12)
        directory.mkdir()
        os.utime(directory, (1, 1))
        result = self.create_backup(False)
        self.assertFalse(old_plain.exists())
        self.assertFalse(old_gzip.exists())
        for path in preserved:
            self.assertEqual(path.read_bytes(), b'old')
        self.assertTrue(link.is_symlink())
        self.assertEqual(target.read_bytes(), b'outside')
        self.assertTrue(directory.is_dir())
        self.assertEqual(young.read_bytes(), b'X'*131073)
        self.assertEqual(gzip.decompress(result.read_bytes()), b'X'*131073)
        self.assertEqual(set(self.out.iterdir()), set(preserved + [young, link, directory, result]))

    def create_backup(self, plain=True, **kwargs):
        before = set(self.out.iterdir())
        self.finish(self.run_dump(plain, **kwargs))
        new = set(self.out.iterdir()) - before
        self.assertEqual(len(new), 1)
        return new.pop()

    def test_keep_days_zero_preserves_old_backups(self):
        old = self.create_backup()
        os.utime(old, (1, 1))
        self.create_backup(keep_days=0)
        self.assertEqual(old.read_bytes(), b'X'*131073)

    def test_prune_never_targets_different_database(self):
        # Old filenames collapsed these two database names into the same prefix.
        other = self.create_backup(DB_NAME='fixture+alt')
        os.utime(other, (1, 1))
        self.create_backup(DB_NAME='fixture_alt')
        self.assertEqual(other.read_bytes(), b'X'*131073)

    def test_prune_never_targets_different_server(self):
        other_host = self.create_backup(DB_HOST='127.0.0.2')
        other_port = self.create_backup(DB_PORT='2')
        for path in (other_host, other_port):
            os.utime(path, (1, 1))
        self.create_backup()
        for path in (other_host, other_port):
            self.assertEqual(path.read_bytes(), b'X'*131073)

    def test_positive_keep_days_overrides_default(self):
        expired = self.create_backup()
        retained = self.create_backup()
        now = time.time()
        os.utime(expired, (now-3*86400, now-3*86400))
        os.utime(retained, (now-86400, now-86400))
        self.create_backup(keep_days=2)
        self.assertFalse(expired.exists())
        self.assertEqual(retained.read_bytes(), b'X'*131073)

    def test_prune_does_not_delete_manual_sql(self):
        manual = self.out / 'manual_backup.sql'
        manual.write_bytes(b'manual')
        os.utime(manual, (1, 1))
        self.create_backup()
        self.assertEqual(manual.read_bytes(), b'manual')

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
