#!/usr/bin/env python3
"""DigiWP out-of-band incident agent. Runs on the authorized WordPress host,
not inside the site's PHP process. The only network actions are read and start
for explicitly enrolled sites; no arbitrary shell, paths, credentials or URLs.
"""
import argparse
import contextlib
import datetime as dt
import fcntl
import gzip
import hashlib
import hmac
import ipaddress
import json
import os
from pathlib import Path, PurePosixPath
import re
import shutil
import sqlite3
import stat
import subprocess
import tarfile
import threading
import time
import urllib.parse
import urllib.request
import uuid
import zipfile
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

VERSION = "1.0.1"
UTC = dt.timezone.utc
HOST_RE = re.compile(r"^[a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?$")
SLUG_RE = re.compile(r"^[a-z0-9][a-z0-9_-]{0,99}$")
VER_RE = re.compile(r"^[0-9][a-zA-Z0-9._-]{0,39}$")
CODE = re.compile(r"\.(?:php[0-9]*|phtml|pht|phar|inc|js|mjs|html?|svg|ini|conf)$", re.I)
WP_PATH = re.compile(r"(?:^|/)(?:wp-admin|wp-content|wp-includes|wp-json)(?:/|$)|(?:^|/)(?:wp-login|wp-cron|xmlrpc|wp-config|events|stores)\.php|sitemap[0-9]+\.xml", re.I)
KNOWN = {
    "c578fb9a8efefc5b6489a82a200c55a57bc3114dae2d0c34da9bd81ef04b71e3",
    "e4400fabd3b3a43f74e57067e4cd36c0742394f89f2026f82a3c7b2ec15d844a",
    "65ec30a2e34759ef9abffcc5786496c075f85b43d9ef29a62230869a1e30a3b7",
    "b1153f84e2ae9732e3da167758e485dbe9a1453d5c111a166a570b4788f19868",
    "205d412c3b2636d923db26607ed3517113c42e1d3be985af879cdae1bff2895f",
    "a32d8a7c076095f192c58a288fbe4550d47e1ce95899151d6b3d9bcd06dda920",
    "432c8d7ec6843b1c517c1ca66997423fa815592e51fec9395e2b3483694b9153",
}
PACKED = re.compile(rb"\b(?:base64_decode|gzinflate|gzuncompress)\s*\(", re.I)
EXEC = re.compile(rb"\b(?:eval|assert)\s*\(", re.I)
DIRECT = re.compile(rb"\b(?:eval|system|exec|shell_exec|passthru)\s*\(\s*\$_(?:GET|POST|REQUEST|COOKIE)\s*\[", re.I)
DB_MARKERS = re.compile(rb"(?:eval\s*\(\s*(?:base64_decode|gzinflate)|<script\b|<iframe\b|(?:auto_prepend_file|gzinflate\s*\()|sitemap[0-9]+\.xml|google-site-verification)", re.I)
MAX_FILE = 32 * 1024 * 1024
MAX_ARCHIVE = 512 * 1024 * 1024
MAX_UNPACKED = 2 * 1024 * 1024 * 1024
PRIVATE_HOSTS = {"wordpress.org", "downloads.wordpress.org", "api.wordpress.org"}
RETENTION_DAYS = 90
WORK_LOCK = threading.Lock()

def now():
    return dt.datetime.now(UTC).isoformat()

def sha(path, algorithm="sha256"):
    h = hashlib.new(algorithm)
    with open(path, "rb") as f:
        for b in iter(lambda: f.read(1024*1024), b""):
            h.update(b)
    return h.hexdigest()

def atomic_json(path, data):
    tmp = path.with_name(path.name + ".new")
    with open(tmp, "w", encoding="utf-8") as f:
        os.fchmod(f.fileno(), 0o600)
        json.dump(data, f, ensure_ascii=False)
        f.flush()
        os.fsync(f.fileno())
    os.replace(tmp, path)

def run(args, **kw):
    return subprocess.run(args, check=True, timeout=kw.pop("timeout", 120),
                          stderr=subprocess.DEVNULL, **kw)

def docker_inspect(name):
    if not re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9_.-]{0,160}", name):
        raise RuntimeError("invalid configured container name")
    return json.loads(run(["docker","inspect",name], stdout=subprocess.PIPE).stdout)[0]

def config(path):
    p = Path(path)
    if p.is_symlink() or p.stat().st_mode & 0o077:
        raise RuntimeError("agent configuration must be private")
    c = json.loads(p.read_text())
    base = Path(c["state_dir"]).resolve()
    base.mkdir(mode=0o700, parents=True, exist_ok=True)
    if base.stat().st_mode & 0o077:
        raise RuntimeError("state directory must be private")
    c["base"] = base
    return c

@contextlib.contextmanager
def db(c):
    con = sqlite3.connect(c["base"]/"evidence.sqlite", timeout=30)
    con.execute("PRAGMA journal_mode=WAL")
    con.execute("PRAGMA busy_timeout=30000")
    con.executescript("""
      CREATE TABLE IF NOT EXISTS events(
        fingerprint TEXT PRIMARY KEY, ts INTEGER NOT NULL, host TEXT NOT NULL,
        kind TEXT NOT NULL, method TEXT, path TEXT, status INTEGER, peer TEXT, details TEXT);
      CREATE INDEX IF NOT EXISTS event_host_ts ON events(host,ts DESC);
      CREATE TABLE IF NOT EXISTS archive_chunks(
        name TEXT PRIMARY KEY, host TEXT NOT NULL, hour INTEGER NOT NULL,
        first_ts INTEGER NOT NULL, last_ts INTEGER NOT NULL, count INTEGER NOT NULL,
        digest TEXT NOT NULL, bytes INTEGER NOT NULL);
      CREATE INDEX IF NOT EXISTS archive_host_hour ON archive_chunks(host,hour);
      CREATE INDEX IF NOT EXISTS archive_host_last ON archive_chunks(host,last_ts DESC);
      CREATE INDEX IF NOT EXISTS events_ts ON events(ts);
      CREATE TABLE IF NOT EXISTS cursors(key TEXT PRIMARY KEY, offset INTEGER NOT NULL);
      CREATE TABLE IF NOT EXISTS files(host TEXT,path TEXT,mtime INTEGER,size INTEGER,digest TEXT,
        PRIMARY KEY(host,path));
      CREATE TABLE IF NOT EXISTS metadata(key TEXT PRIMARY KEY,value TEXT);
    """)
    try:
        with con:
            yield con
    finally:
        con.close()

def clean_host(raw):
    return str(raw or "").lower().split(":")[0].rstrip(".")

def clean_path(raw):
    p = str(raw or "/").split("?",1)[0].split("#",1)[0]
    p = re.sub(r"[\x00-\x20\x7f]", "", p)
    p = re.sub(r"(?i)(?:[A-Za-z0-9_-]{36,}|%[0-9a-f]{2}(?:%[0-9a-f]{2}){5,})", "[redacted]", p)
    return p[:300] or "/"

def epoch(value):
    try: return int(dt.datetime.fromisoformat(str(value).replace("Z","+00:00")).timestamp())
    except (ValueError,TypeError): return None

def event_from_line(line, monitored):
    try: x = json.loads(line)
    except (ValueError,TypeError): return None
    host = clean_host(x.get("RequestHost"))
    ts = epoch(x.get("StartUTC") or x.get("time"))
    if not ts or not HOST_RE.fullmatch(host): return None
    raw = x.get("RequestPath","/")
    path = clean_path(raw)
    method = str(x.get("RequestMethod",""))[:12].upper()
    try: status = int(x.get("DownstreamStatus",0))
    except (ValueError,TypeError): status = 0
    # Preserve security-relevant access metadata, not credentials, cookies,
    # query values, request bodies or raw Authorization headers.
    if host not in monitored and not WP_PATH.search(path): return None
    if method not in ("POST","PUT","PATCH","DELETE") and not WP_PATH.search(path) and not CODE.search(path):
        return None
    peer = str(x.get("ClientHost",""))
    try: peer = str(ipaddress.ip_address(peer))
    except ValueError: peer = ""
    detail = {"peer_is_not_verified_origin": True}
    fp = hashlib.sha256(json.dumps([x.get("StartUTC"),host,method,path,status,peer,x.get("RequestCount")],separators=(",",":")).encode()).hexdigest()
    return (fp,ts,host,"http",method,path,status,peer,json.dumps(detail))

def collect_http(c, con):
    src = Path(c["proxy_log"])
    monitored = set(c.get("monitor_hosts",[])) | set(c.get("sites",{})) | set(c.get("monitor_sites",{}))
    total = 0
    archive_cache={}
    cutoff=int(time.time())//3600*3600
    expired=(int(time.time())-RETENTION_DAYS*86400)//3600*3600
    for p in sorted(src.parent.glob(src.name+"*"),key=lambda x:x.stat().st_mtime):
        if not p.is_file() or p.is_symlink(): continue
        st=p.stat(); compressed=p.suffix==".gz"
        key=f"{st.st_dev}:{st.st_ino}:{'gz' if compressed else 'raw'}"
        row=con.execute("SELECT offset FROM cursors WHERE key=?",(key,)).fetchone()
        pos=int(row[0]) if row else 0
        if compressed and pos==st.st_size: continue
        if not compressed and pos>st.st_size: pos=0
        try:
            with (gzip.open(p,"rb") if compressed else open(p,"rb")) as f:
                if not compressed: f.seek(pos)
                batch=[]
                while True:
                    start=f.tell(); line=f.readline(1024*1024)
                    if not line: break
                    if not line.endswith(b"\n") and not compressed:
                        f.seek(start);break
                    item=event_from_line(line,monitored)
                    if item and item[1]>=expired:
                        if item[1]>=cutoff or item[0] not in archived_fingerprints(c,con,item[2],item[1]//3600*3600,archive_cache):
                            batch.append(item)
                    if len(batch)>=1000:
                        con.executemany("INSERT OR IGNORE INTO events VALUES(?,?,?,?,?,?,?,?,?)",batch);total+=len(batch);batch=[]
                if batch:
                    con.executemany("INSERT OR IGNORE INTO events VALUES(?,?,?,?,?,?,?,?,?)",batch);total+=len(batch)
                end=st.st_size if compressed else f.tell()
                con.execute("INSERT OR REPLACE INTO cursors VALUES(?,?)",(key,end))
                con.commit()
        except (OSError,EOFError) as e:
            con.execute("INSERT OR REPLACE INTO metadata VALUES('last_log_error',?)",(type(e).__name__,))
    con.execute("INSERT OR REPLACE INTO metadata VALUES('last_collection',?)",(now(),))
    con.commit()
    return total

# Completed UTC hours are stored as private, immutable gzip JSONL chunks.
# The index is committed in the same SQLite transaction as removal of hot rows.
# A crash before commit can leave an unindexed archive, but cannot lose rows.
ARCHIVE_BATCH = 10000
ARCHIVE_LEVEL = 6

def archive_dir(c):
    p=c["base"]/"archives"
    p.mkdir(mode=0o700,exist_ok=True)
    if p.is_symlink() or p.stat().st_mode & 0o077:
        raise RuntimeError("archive directory must be private")
    return p

@contextlib.contextmanager
def archive_lock(c, exclusive=False):
    with open(c["base"]/"archives.lock","a") as f:
        fcntl.flock(f,fcntl.LOCK_EX if exclusive else fcntl.LOCK_SH)
        yield

def archive_path(c,name):
    if not re.fullmatch(r"[0-9]{10}-[a-f0-9]{32}\.jsonl\.gz",name):
        raise RuntimeError("invalid archive index")
    p=archive_dir(c)/name
    if p.is_symlink():raise RuntimeError("archive symlink refused")
    return p

def read_archive(c,rec):
    name,host,hour,first,last,count,digest,size=rec
    p=archive_path(c,name)
    if p.stat().st_size!=size:raise RuntimeError("archive size mismatch")
    h=hashlib.sha256();rows=[]
    try:
        with gzip.open(p,"rb") as f:
            for line in f:
                h.update(line)
                r=json.loads(line)
                if len(r)!=9 or r[2]!=host or not first<=r[1]<=last or r[1]//3600*3600!=hour:
                    raise RuntimeError("archive row mismatch")
                rows.append(tuple(r))
                if len(rows)>count:raise RuntimeError("archive row count mismatch")
    except (OSError,EOFError,ValueError) as e:
        raise RuntimeError("archive unreadable or corrupt") from e
    if len(rows)!=count or h.hexdigest()!=digest:raise RuntimeError("archive integrity mismatch")
    return rows

def archived_fingerprints(c,con,host,hour,cache):
    key=(host,hour)
    if key not in cache:
        found=set()
        for rec in con.execute("SELECT * FROM archive_chunks WHERE host=? AND hour=?",(host,hour)):
            found.update(r[0] for r in read_archive(c,rec))
        cache[key]=found
    return cache[key]

def write_archive(c,rows,host,hour):
    name=f"{hour:010d}-{uuid.uuid4().hex}.jsonl.gz"
    p=archive_path(c,name);tmp=p.with_suffix(".tmp")
    h=hashlib.sha256()
    try:
        with open(tmp,"xb") as raw:
            os.fchmod(raw.fileno(),0o600)
            with gzip.GzipFile(filename="",mode="wb",compresslevel=ARCHIVE_LEVEL,fileobj=raw,mtime=0) as z:
                for row in rows:
                    line=(json.dumps(row,ensure_ascii=False,separators=(",",":"))+"\n").encode("utf-8")
                    h.update(line);z.write(line)
            raw.flush();os.fsync(raw.fileno())
        os.replace(tmp,p)
        fd=os.open(p.parent,os.O_RDONLY)
        try:os.fsync(fd)
        finally:os.close(fd)
        rec=(name,host,hour,min(r[1] for r in rows),max(r[1] for r in rows),len(rows),h.hexdigest(),p.stat().st_size)
        if read_archive(c,rec)!=rows:raise RuntimeError("archive read-back verification failed")
        return rec
    finally:
        if tmp.exists():tmp.unlink()

def archive_events(c,con,now_ts=None):
    t=int(time.time()) if now_ts is None else int(now_ts)
    cutoff=t//3600*3600
    expired=(t-RETENTION_DAYS*86400)//3600*3600
    moved=0;duplicates=0;compressed=0
    with archive_lock(c,exclusive=True):
        # Keep every in-retention event. Never discard a row to meet a count cap.
        buckets=con.execute("SELECT DISTINCT host,(ts/3600)*3600 FROM events WHERE ts<? AND ts>=? ORDER BY 2",(cutoff,expired)).fetchall()
        for host,hour in buckets:
            seen=archived_fingerprints(c,con,host,hour,{})
            while True:
                rows=con.execute("SELECT * FROM events WHERE host=? AND ts>=? AND ts<? ORDER BY ts,fingerprint LIMIT ?",(host,hour,hour+3600,ARCHIVE_BATCH)).fetchall()
                if not rows:break
                fresh=[r for r in rows if r[0] not in seen]
                rec=write_archive(c,fresh,host,hour) if fresh else None
                with con:
                    if rec:
                        con.execute("INSERT INTO archive_chunks VALUES(?,?,?,?,?,?,?,?)",rec)
                    con.executemany("DELETE FROM events WHERE fingerprint=?",[(r[0],) for r in rows])
                seen.update(r[0] for r in fresh)
                moved+=len(fresh);duplicates+=len(rows)-len(fresh)
                if rec:compressed+=rec[-1]
        # Retention is defined by whole UTC hours, not the DB's row count.
        obsolete=con.execute("SELECT name FROM archive_chunks WHERE hour<?",(expired,)).fetchall()
        with con:
            con.execute("DELETE FROM archive_chunks WHERE hour<?",(expired,))
            con.execute("DELETE FROM events WHERE ts<?",(expired,))
            con.execute("INSERT OR REPLACE INTO metadata VALUES(?,?)",("last_archive",now()))
        for (name,) in obsolete:archive_path(c,name).unlink(missing_ok=True)
        # Only unindexed, complete files older than a day may be leftovers
        # from an interrupted archive transaction; leave them for inspection.
        total,bytes_=con.execute("SELECT COALESCE(SUM(count),0),COALESCE(SUM(bytes),0) FROM archive_chunks").fetchone()
    return {"archived":moved,"deduplicated":duplicates,"gzip_bytes_written":compressed,"archive_events":total,"archive_bytes":bytes_}

def compact_evidence(c,con,force=False):
    # Keep the live file-baseline index in SQLite. Reclaim only unused pages.
    pages=con.execute("PRAGMA page_count").fetchone()[0]
    free=con.execute("PRAGMA freelist_count").fetchone()[0]
    size=con.execute("PRAGMA page_size").fetchone()[0]
    last=con.execute("SELECT value FROM metadata WHERE key='last_vacuum'").fetchone()
    due=not last or int(time.time())-int(last[0])>=86400
    if free and (force or (due and free*size>=16*1024*1024 and free>=pages*.15)):
        if shutil.disk_usage(c["base"]).free>=pages*size*2+64*1024*1024:
            con.commit()
            con.execute("VACUUM")
            with con:con.execute("INSERT OR REPLACE INTO metadata VALUES(?,?)",("last_vacuum",str(int(time.time()))))
            con.execute("PRAGMA wal_checkpoint(TRUNCATE)").fetchall()



def walk_files(root, monitor=False):
    for directory, dirs, files in os.walk(root,followlinks=False):
        d=Path(directory)
        for name in list(dirs):
            p=d/name
            if p.is_symlink(): yield p;dirs.remove(name)
            elif monitor and name in (".git","node_modules","cache","cb-backups","upgrade"): dirs.remove(name)
        for name in files: yield d/name

def monitored_file(p):
    return CODE.search(p.name) or p.name in (".htaccess",".user.ini","robots.txt","wp-config.php")

def file_changes(c,con):
    for host,entry in {**c.get("monitor_sites",{}),**c.get("sites",{})}.items():
        root=Path(entry["root"])
        if not root.is_dir():continue
        old={r[0]:(r[1],r[2],r[3]) for r in con.execute("SELECT path,mtime,size,digest FROM files WHERE host=?",(host,))}
        current={}
        for p in walk_files(root,monitor=True):
            if not monitored_file(p):continue
            try:
                s=p.lstat()
                if not stat.S_ISREG(s.st_mode):continue
                rel=str(p.relative_to(root));prev=old.get(rel)
                digest=prev[2] if prev and prev[:2]==(s.st_mtime_ns,s.st_size) else sha(p)
                current[rel]=(s.st_mtime_ns,s.st_size,digest)
                if old and (not prev or prev[2]!=digest):
                    t=int(time.time());detail=json.dumps({"change":"modified" if prev else "created","sha256":digest,"previous_sha256":prev[2] if prev else None,"mtime":int(s.st_mtime)})
                    fp=hashlib.sha256(f"{host}|{rel}|{s.st_mtime_ns}|{digest}".encode()).hexdigest()
                    con.execute("INSERT OR IGNORE INTO events VALUES(?,?,?,?,?,?,?,?,?)",(fp,t,host,"file",None,rel,None,None,detail))
            except OSError:continue
        if old:
            for rel in old.keys()-current.keys():
                t=int(time.time());fp=hashlib.sha256(f"{host}|{rel}|removed|{t}".encode()).hexdigest()
                con.execute("INSERT OR IGNORE INTO events VALUES(?,?,?,?,?,?,?,?,?)",(fp,t,host,"file",None,rel,None,None,json.dumps({"change":"removed","previous_sha256":old[rel][2]})))
        con.execute("DELETE FROM files WHERE host=?",(host,))
        con.executemany("INSERT INTO files VALUES(?,?,?,?,?)",[(host,k,*v) for k,v in current.items()])
        con.commit()

def collect(c):
    with open(c["base"]/"collector.lock","a") as lock:
        try:fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
        except BlockingIOError:return
        with db(c) as con:
            n=collect_http(c,con)
            last=con.execute("SELECT value FROM metadata WHERE key=?",("last_file_collection",)).fetchone()
            if not last or int(time.time())-int(last[0])>=300:
                file_changes(c,con)
                con.execute("INSERT OR REPLACE INTO metadata VALUES(?,?)",("last_file_collection",str(int(time.time()))));con.commit()
            stats=archive_events(c,con)
            compact_evidence(c,con)
        print(json.dumps({"collected":n,**stats}),flush=True)

def evidence(c,host,limit=100,since=None,until=None):
    limit=min(max(int(limit),1),200)
    with archive_lock(c):
        with db(c) as con:
            con.execute("BEGIN")
            params=[host];where="host=?"
            if since is not None:where+=" AND ts>=?";params.append(int(since))
            if until is not None:where+=" AND ts<=?";params.append(int(until))
            hot_total,hot_first,hot_last=con.execute("SELECT count(*),min(ts),max(ts) FROM events WHERE host=?",(host,)).fetchone()
            arch_total,arch_first,arch_last,arch_bytes=con.execute("SELECT COALESCE(SUM(count),0),min(first_ts),max(last_ts),COALESCE(SUM(bytes),0) FROM archive_chunks WHERE host=?",(host,)).fetchone()
            rows=con.execute("SELECT * FROM events WHERE "+where+" ORDER BY ts DESC,fingerprint DESC LIMIT ?",(*params,limit)).fetchall()
            ap=[host];aw="host=?"
            if since is not None:aw+=" AND last_ts>=?";ap.append(int(since))
            if until is not None:aw+=" AND first_ts<=?";ap.append(int(until))
            for rec in con.execute("SELECT * FROM archive_chunks WHERE "+aw+" ORDER BY last_ts DESC",ap):
                if len(rows)>=limit and rec[4]<rows[-1][1]:break
                rows.extend(r for r in read_archive(c,rec) if (since is None or r[1]>=int(since)) and (until is None or r[1]<=int(until)))
                rows=sorted({r[0]:r for r in rows}.values(),key=lambda r:(r[1],r[0]),reverse=True)[:limit]
            m=dict(con.execute("SELECT key,value FROM metadata"))
    first=min((x for x in (hot_first,arch_first) if x is not None),default=None)
    last=max((x for x in (hot_last,arch_last) if x is not None),default=None)
    return {"total":hot_total+arch_total,"earliest":first,"latest":last,"retention_target_days":RETENTION_DAYS,"last_collection":m.get("last_collection"),
            "storage":{"hot_events":hot_total,"archived_events":arch_total,"gzip_bytes":arch_bytes,"last_archive":m.get("last_archive")},
            "events":[dict(zip(("ts","kind","method","path","status","peer"),r[1:2]+r[3:8]),details=json.loads(r[8])) for r in rows],
            "limitations":["Access records omit secrets and query values.","Peer IP may be a reverse proxy.","Missing history is not evidence of absence."]}


def official_url(url):
    u=urllib.parse.urlsplit(url)
    if u.scheme!="https" or u.hostname not in PRIVATE_HOSTS or u.username or u.password or u.port not in (None,443):
        raise RuntimeError("untrusted WordPress package source")
    return url

class OfficialRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return super().redirect_request(req,fp,code,msg,headers,official_url(newurl))

OPENER=urllib.request.build_opener(OfficialRedirect())

def official_json(url):
    with OPENER.open(official_url(url),timeout=25) as r:
        raw=r.read(16*1024*1024+1)
    if len(raw)>16*1024*1024:raise RuntimeError("API response too large")
    return json.loads(raw)

def download(url,path):
    with OPENER.open(official_url(url),timeout=60) as r,open(path,"wb") as out:
        n=0
        while True:
            b=r.read(1024*1024)
            if not b:break
            n+=len(b)
            if n>MAX_ARCHIVE:raise RuntimeError("archive exceeds size cap")
            out.write(b)
    if not n:raise RuntimeError("empty archive")
    return sha(path)

def unpack(archive,dest,expected_top):
    dest.mkdir(mode=0o700,parents=True,exist_ok=False)
    seen=set();total=0
    with zipfile.ZipFile(archive) as z:
        for e in z.infolist():
            raw=e.filename; pp=PurePosixPath(raw)
            if "\\" in raw or raw.startswith("/") or not pp.parts or pp.parts[0]!=expected_top or ".." in pp.parts or any(":" in x or x in (".","") for x in pp.parts):
                raise RuntimeError("unsafe or unexpected archive path")
            mode=e.external_attr>>16
            if stat.S_ISLNK(mode) or (stat.S_IFMT(mode) not in (0,stat.S_IFREG,stat.S_IFDIR)):
                raise RuntimeError("non-regular archive entry")
            p=dest.joinpath(*pp.parts)
            key=str(p.relative_to(dest)).casefold()
            if key in seen:raise RuntimeError("duplicate archive path")
            seen.add(key);total+=e.file_size
            if total>MAX_UNPACKED or e.file_size>MAX_ARCHIVE:raise RuntimeError("expanded archive exceeds limit")
            if e.is_dir():p.mkdir(parents=True,exist_ok=True);continue
            p.parent.mkdir(parents=True,exist_ok=True)
            with z.open(e) as inp,open(p,"xb") as out:shutil.copyfileobj(inp,out,1024*1024)
        if z.testzip():raise RuntimeError("archive CRC verification failed")
    return dest/expected_top

def core_manifest(version,locale):
    query=urllib.parse.urlencode({"version":version,"locale":locale})
    sums=official_json("https://api.wordpress.org/core/checksums/1.0/?"+query).get("checksums")
    if not isinstance(sums,dict) or len(sums)<1000:raise RuntimeError("official core checksums unavailable")
    return sums

def verify_core(root,sums):
    errors=[]
    for rel,md5 in sums.items():
        if rel.startswith("wp-content/"):continue
        p=root/rel
        if not p.is_file() or p.is_symlink() or sha(p,"md5")!=md5:errors.append(rel)
    return errors

def core_version(root):
    b=(root/"wp-includes/version.php").read_bytes()[:16000]
    m=re.search(rb"\$wp_version\s*=\s*['\"]([0-9.]+)['\"]",b)
    if not m:raise RuntimeError("cannot identify installed core version")
    locale=re.search(rb"\$wp_local_package\s*=\s*['\"]([A-Za-z_]+)['\"]",b)
    return m.group(1).decode(),locale.group(1).decode() if locale else "en_US"

def header(path,key):
    try:
        with open(path,"rb") as f:b=f.read(8192)
    except OSError:return ""
    m=re.search(rb"(?im)^\s*(?:/\*+|\*|//|#|;)?\s*"+key.encode()+rb":\s*([^\r\n]+)",b)
    return m.group(1).decode(errors="replace").strip()[:120] if m else ""

def package_inventory(root):
    result=[]
    for kind,folder in (("plugin","plugins"),("theme","themes")):
        base=root/"wp-content"/folder
        if not base.is_dir() or base.is_symlink():raise RuntimeError("unsupported plugin/theme directory layout")
        for p in sorted(base.iterdir()):
            if p.name=="index.php":continue
            if p.is_symlink():
                result.append({"kind":kind,"slug":p.name,"path":p,"version":"","reason":"symlink"});continue
            if not p.is_dir():
                if CODE.search(p.name):result.append({"kind":kind,"slug":p.stem,"path":p,"version":header(p,"Version"),"reason":"single file"})
                continue
            files=[p/"style.css"] if kind=="theme" else sorted(p.glob("*.php"))
            matches=[f for f in files if f.is_file() and not f.is_symlink() and header(f,"Theme Name" if kind=="theme" else "Plugin Name")]
            v=header(matches[0],"Version") if matches else ""
            result.append({"kind":kind,"slug":p.name,"path":p,"version":v,"reason":"" if matches else "no official package identity"})
    return result

def directory_hashes(root):
    out={}
    for dp,ds,fs in os.walk(root,followlinks=False):
        for name in ds+fs:
            p=Path(dp)/name
            if p.is_symlink():raise RuntimeError("symlink in package")
            if p.is_file():out[str(p.relative_to(root))]=sha(p)
    return out

def safe_copy_tree(src,dst,owner):
    if src.is_symlink() or dst.exists() or dst.is_symlink():raise RuntimeError("unsafe replacement destination")
    shutil.copytree(src,dst,symlinks=False)
    for dp,dirs,files in os.walk(dst,followlinks=False):
        os.chown(dp,*owner);os.chmod(dp,0o755)
        for name in files:
            p=Path(dp)/name;os.chown(p,*owner);os.chmod(p,0o644)

def package_source(item,work,site):
    slug=item["slug"];kind=item["kind"];v=item["version"]
    if not SLUG_RE.fullmatch(slug) or not v or not VER_RE.fullmatch(v) or item["reason"]:raise RuntimeError("package identity requires review")
    trusted=site.get("trusted_packages",{}).get(kind+":"+slug)
    target=work/(kind+"-"+slug+".zip")
    if trusted:
        p=Path(trusted["path"])
        if not p.is_file() or p.is_symlink() or p.stat().st_uid!=0 or p.stat().st_mode&0o022 or sha(p)!=trusted["sha256"]:
            raise RuntimeError("configured private package failed digest or ownership check")
        shutil.copyfile(p,target);digest=sha(target);source="pinned trusted release"
    else:
        query=urllib.parse.urlencode({"action":kind+"_information","request[slug]":slug})
        api=f"https://api.wordpress.org/{kind}s/info/1.2/?"+query
        info=official_json(api)
        if info.get("slug")!=slug or not info.get("download_link"):raise RuntimeError("not in official repository")
        # Preserve the installed version for compatibility, flag outdated
        # packages separately; never silently restore from a random mirror.
        url=info["download_link"] if info.get("version")==v else f"https://downloads.wordpress.org/{kind}/{slug}.{v}.zip"
        digest=download(url,target);source="wordpress.org"
    tree=unpack(target,work/(kind+"-"+slug),slug)
    files=[tree/"style.css"] if kind=="theme" else list(tree.glob("*.php"))
    if not any(p.is_file() and header(p,"Version")==v and header(p,"Theme Name" if kind=="theme" else "Plugin Name") for p in files):
        raise RuntimeError("downloaded package version or identity mismatch")
    # Official archives must have matching plugin checksums when supplied.
    if source=="wordpress.org" and kind=="plugin":
        try: checks=official_json("https://downloads.wordpress.org/plugin-checksums/"+slug+"/"+v+".json").get("files")
        except Exception:checks=None
        if isinstance(checks,dict) and checks:
            for rel,sums in checks.items():
                p=tree/rel
                digest_list=sums.get("md5") if isinstance(sums,dict) else None
                if isinstance(digest_list,str):digest_list=[digest_list]
                if digest_list and (not p.is_file() or sha(p,"md5") not in digest_list):raise RuntimeError("official plugin checksum mismatch")
    return tree,digest,source

def db_command(site,sql=None,dump=False,stdout=None):
    name=site["database"]
    # Credentials stay in the DB container's environment and are never printed.
    script='export MYSQL_PWD="${MARIADB_ROOT_PASSWORD:-$MYSQL_ROOT_PASSWORD}"; db="${MARIADB_DATABASE:-$MYSQL_DATABASE}"; test -n "$db" && '

    if dump:
        script+='exec mariadb-dump -uroot --single-transaction --quick --skip-extended-insert --hex-blob --routines --triggers --events --databases "$db"'
        return run(["docker","exec",name,"sh","-c",script],stdout=stdout,timeout=3600)
    script+='exec mariadb -uroot --batch --raw --skip-column-names "$db" -e "$1"'
    return run(["docker","exec",name,"sh","-c",script,"sh",sql],stdout=subprocess.PIPE,timeout=90).stdout

def snapshot(root,site,inc):
    usage=0;files=0
    for dp,ds,fs in os.walk(root,followlinks=False):
        ds[:]=[n for n in ds if not (Path(dp)/n).is_symlink()]
        for f in fs:
            try:
                st=(Path(dp)/f).lstat()
                if stat.S_ISREG(st.st_mode):usage+=st.st_size;files+=1
            except OSError:raise RuntimeError("cannot inventory complete backup")
    # The backup may be large; fail before touching live files, not midway.
    estimate=db_command(site,"SELECT COALESCE(SUM(data_length+index_length),0) FROM information_schema.tables WHERE table_schema=DATABASE()").decode().strip()
    if not estimate.isdigit():raise RuntimeError("cannot estimate database backup size")
    if shutil.disk_usage(inc).free<usage*2+int(estimate)*2+512*1024*1024:raise RuntimeError("insufficient free space for evidence backup and staging")
    tar=inc/"files.tar.gz"
    run(["tar","--one-file-system","-czf",str(tar),"-C",str(root),"."],timeout=3600)
    with tarfile.open(tar,"r:gz") as tf:
        count=sum(1 for m in tf if m.isfile())
    if count<files:raise RuntimeError("file snapshot incomplete")
    sql=inc/"database.sql"
    with open(sql,"wb") as f:db_command(site,dump=True,stdout=f)
    with open(sql,"rb") as f:
        f.seek(max(0,sql.stat().st_size-4096));tail=f.read()
    if b"Dump completed" not in tail:raise RuntimeError("database dump completion marker missing")
    return {"file_count":count,"archive_sha256":sha(tar),"database_sha256":sha(sql),"database_bytes":sql.stat().st_size,"verified_archive_read":True,"restore_tested":False}

def db_audit(site,sql):
    hits=[];count=0;lines=0;tables=set();defined_tables=set();objects=[];hex_values=0
    with open(sql,"rb") as f:
        for line in f:
            lines+=1
            m=re.match(rb"INSERT INTO \x60([A-Za-z0-9_]+)\x60",line)
            if m:tables.add(m.group(1).decode())
            definition=re.match(rb"CREATE TABLE (?:IF NOT EXISTS )?\x60([A-Za-z0-9_]+)\x60",line)
            if definition:defined_tables.add(definition.group(1).decode())
            flagged=bool(DB_MARKERS.search(line))
            # --hex-blob represents binary columns as hex. Inspect bounded
            # decoded literal bytes as data, never evaluate their contents.
            if m:
                for token in re.finditer(rb"(?<![A-Za-z0-9])0x([0-9A-Fa-f]{16,})",line):
                    hex_values+=1
                    try:
                        if len(token.group(1))>2*MAX_FILE:
                            flagged=True
                            continue
                        decoded=bytes.fromhex(token.group(1).decode("ascii"))
                        if DB_MARKERS.search(decoded) or hashlib.sha256(decoded).hexdigest() in KNOWN:flagged=True
                    except ValueError:continue
            if flagged:
                count+=1
                if len(hits)<100:hits.append({"table":m.group(1).decode() if m else None,"line":lines,"sha256":hashlib.sha256(line).hexdigest(),"reason":"embedded code or SEO indicator; review"})
            if re.match(rb"(?i)(?:/\*![0-9]+\s+)?CREATE.*\b(?:TRIGGER|EVENT|PROCEDURE|FUNCTION)\b",line):
                objects.append({"line":lines,"sha256":hashlib.sha256(line).hexdigest()})
    admins=[]
    table_names=db_command(site,"SHOW TABLES").decode(errors="replace").splitlines()
    for t in table_names:
        if not re.fullmatch(r"[A-Za-z0-9_]+_users",t):continue
        prefix=t[:-5];meta=prefix+"usermeta"
        if meta not in table_names:continue
        q=f"SELECT u.ID,HEX(u.user_login),u.user_registered FROM \x60{t}\x60 u JOIN \x60{meta}\x60 m ON m.user_id=u.ID WHERE m.meta_key LIKE '%capabilities' AND (m.meta_value LIKE '%administrator%' OR m.meta_value LIKE '%manage_options%')"
        for row in db_command(site,q).decode(errors="replace").splitlines():
            parts=row.split("\t")
            if len(parts)==3:
                try:admins.append({"id":int(parts[0]),"login":bytes.fromhex(parts[1]).decode(errors="replace"),"registered":parts[2]})
                except ValueError:continue
    missing_tables=sorted(set(table_names)-defined_tables)
    return {"dump_lines":lines,"tables_with_rows":len(tables),"database_tables":len(table_names),"dump_tables":len(defined_tables),"tables_without_dump_definition":missing_tables,"decoded_hex_literals":hex_values,"marker_count":count,"findings":hits,"executable_database_objects":objects[:100],"administrators":admins,"review_required":True}

def scan_code(root,sums,clean_packages,inc):
    findings=[];count=0;checked=0;known=0;quarantine=[];seen=set();hashed=0;large_uninspected=0;trusted_count=0
    for p in walk_files(root):
        rel=str(p.relative_to(root))
        if p.is_symlink():
            findings.append({"path":rel,"reason":"symlink requires review"});continue
        if not p.is_file():continue
        # Officially reconstructed core and package files were byte-verified.
        if rel in sums and not rel.startswith("wp-content/"):trusted_count+=1;continue
        if any(rel.startswith(x+"/") for x in clean_packages):trusted_count+=1;continue
        try:
            h=sha(p);hashed+=1
            if h in KNOWN:
                dest=inc/"quarantined"/rel;dest.parent.mkdir(parents=True,exist_ok=True)
                shutil.copy2(p,dest)
                if sha(dest)!=h or sha(p)!=h:raise RuntimeError("quarantine digest changed")
                p.unlink();known+=1;quarantine.append({"path":rel,"sha256":h});continue
            if p.stat().st_size>MAX_FILE:
                large_uninspected+=1
                findings.append({"path":rel,"reason":"file hashed but exceeds full-content inspection limit","sha256":h});continue
            b=p.read_bytes()
            if not monitored_file(p) and b"<?php" not in b.lower() and b"<?=" not in b:continue
            checked+=1
            if not monitored_file(p):
                findings.append({"path":rel,"reason":"PHP marker in non-code file","sha256":h})
            if DIRECT.search(b) or (PACKED.search(b) and EXEC.search(b)):
                findings.append({"path":rel,"reason":"potential obfuscated or request-driven code","sha256":h})
            if p.name in (".htaccess",".user.ini","robots.txt","wp-config.php","wp-config-docker.php"):
                if re.search(rb"(?:auto_prepend_file|sitemap[0-9]+\.xml|<script|gzinflate|base64_decode\s*\()",b,re.I):
                    findings.append({"path":rel,"reason":"configuration or SEO anomaly","sha256":h})
            if "/" not in rel and re.search(rb"google-site-verification",b,re.I):
                findings.append({"path":rel,"reason":"unverified search-engine ownership file","sha256":h})
            if (rel.startswith(("wp-admin/","wp-includes/")) or "/" not in rel or rel.startswith(("wp-content/uploads/","wp-content/mu-plugins/"))) and re.search(rb"<\?(?:php\b|=)",b,re.I):
                if rel not in ("wp-config.php","wp-config-docker.php","wp-config-sample.php") and not re.fullmatch(rb"\s*<\?php\s*(?://[^\r\n]*\s*)?(?:\?>)?\s*",b,re.I) and rel not in seen:
                    seen.add(rel);findings.append({"path":rel,"reason":"unverified executable outside a trusted package","sha256":h})
        except OSError:findings.append({"path":rel,"reason":"unreadable file"})
    count=len(findings)
    return {"checked":checked,"files_hashed":hashed,"trusted_files":trusted_count,"large_uninspected":large_uninspected,"finding_count":count,"findings":findings[:200],"quarantined_count":known,"quarantined":quarantine}

def confirmed_evidence(root):
    results=[]
    for p in walk_files(root):
        if p.is_symlink() or not p.is_file() or not monitored_file(p):continue
        try:
            if p.stat().st_size>MAX_FILE:continue
            h=sha(p)
            if h in KNOWN:results.append({"path":str(p.relative_to(root)),"sha256":h,"mtime":int(p.stat().st_mtime)})
        except OSError:continue
    return results

def assert_offline(site):
    if docker_inspect(site["container"])["State"]["Running"]:
        raise RuntimeError("WordPress container restarted during incident; writes stopped")

def state_path(c,site_id):
    if not re.fullmatch(r"[A-Za-z0-9_-]{1,100}",site_id):raise ValueError("invalid site id")
    return c["base"]/("state-"+site_id+".json")

def get_state(c,site_id):
    p=state_path(c,site_id)
    return json.loads(p.read_text()) if p.is_file() else {"state":"idle","site_id":site_id}

def validate_site(c,host,site_id):
    if not HOST_RE.fullmatch(host) or not re.fullmatch(r"[A-Za-z0-9_-]{1,100}",site_id):raise ValueError("invalid site")
    entry=c.get("sites",{}).get(host)
    if not entry or not hmac.compare_digest(str(entry.get("site_id","")),site_id):raise ValueError("site is not enrolled")
    return entry

def validate_host_layout(site):
    wp=docker_inspect(site["container"]);dbi=docker_inspect(site["database"])
    root=Path(site["root"]).resolve()
    mounts=[Path(m["Source"]).resolve() for m in wp.get("Mounts",[]) if m["Destination"]=="/var/www/html"]
    if mounts!=[root] or not root.is_dir() or not (root/"wp-settings.php").is_file():raise RuntimeError("configured webroot does not match dedicated container")
    if wp["Id"]==dbi["Id"] or not dbi["State"]["Running"]:raise RuntimeError("separate running database required")
    if not wp["State"]["Running"]:raise RuntimeError("site already offline; manual recovery required")
    # Shared webroots and shared reverse proxies are not eligible for one-click isolation.
    all_ids=run(["docker","ps","-q"],stdout=subprocess.PIPE).stdout.decode().split()
    for ident in all_ids:
        other=docker_inspect(ident)
        if other["Id"]==wp["Id"]:continue
        for m in other.get("Mounts",[]):
            source=Path(m["Source"]).resolve()
            if source==root or root in source.parents or (source in root.parents and source!=Path("/var/lib/docker") and source!=Path("/mnt/volume-hel1-1/docker")):
                if source!=Path("/var/run/docker.sock") and not str(m.get("Destination","")).startswith(("/var/lib/docker","/host/","/hostfs/")):raise RuntimeError("webroot shared with another running container")
    return root,wp

def recovery(c,host,site_id,initial):
    s=initial.copy();site=validate_site(c,host,site_id)
    inc=c["base"]/"incidents"/s["incident_id"];inc.mkdir(mode=0o700,parents=True,exist_ok=True)
    def step(stage,**extra):
        s.update(stage=stage,updated_at=now(),**extra);atomic_json(state_path(c,site_id),s)
    try:
        step("preflight",state="running")
        root,wp=validate_host_layout(site)
        # No WordPress or PHP from the compromised installation is executed.
        step("isolating",restart_policy=wp["HostConfig"].get("RestartPolicy",{}))
        run(["docker","update","--restart=no",site["container"]],stdout=subprocess.DEVNULL,timeout=30)
        run(["docker","stop","-t","15",site["container"]],stdout=subprocess.DEVNULL,timeout=45)
        if docker_inspect(site["container"])["State"]["Running"]:raise RuntimeError("isolation failed")
        step("snapshot",isolated=True)
        snap=snapshot(root,site,inc);step("database_audit",backup=snap)
        initial_evidence=confirmed_evidence(root)
        step("database_audit",confirmed_files=initial_evidence)
        audit=db_audit(site,inc/"database.sql")
        timeline=evidence(c,host,100)
        step("inventory",database=audit,evidence=timeline)
        version,locale=core_version(root)
        if locale!="en_US":raise RuntimeError("localized core needs a pinned trusted archive")
        sums=core_manifest(version,locale)
        core_before=verify_core(root,sums)
        inventory=package_inventory(root)
        owner=(root.stat().st_uid,root.stat().st_gid)
        restored=[];blocked=[];prepared=[];clean_packages=[]
        work=inc/"packages";work.mkdir(mode=0o700)
        step("download_core",core={"version":version,"locale":locale,"modified_or_missing_before":core_before[:200]})
        corezip=work/"wordpress.zip"
        core_digest=download(f"https://wordpress.org/wordpress-{version}.zip",corezip)
        core=unpack(corezip,work/"core","wordpress")
        if verify_core(core,sums):raise RuntimeError("downloaded core failed official checksum verification")
        step("download_packages")
        for item in inventory:
            label={k:v for k,v in item.items() if k!="path"}
            try:
                if item["kind"]=="plugin" and item["path"].name=="hello.php" and (core/"wp-content/plugins/hello.php").is_file():
                    prepared.append((item,core/"wp-content/plugins/hello.php",sha(core/"wp-content/plugins/hello.php"),"bundled WordPress core"))
                    continue
                tree,digest,source=package_source(item,work,site);prepared.append((item,tree,digest,source))
            except Exception as e:blocked.append(dict(label,reason=str(e)[:160]))
        assert_offline(site)
        step("replace_core",packages={"prepared":len(prepared),"unresolved":blocked})
        # Build replacements in a sibling directory on the same filesystem.
        # The original directories are moved, never merged, and kept as evidence.
        stage=root.parent/(".digiwp-incident-"+s["incident_id"]);stage.mkdir(mode=0o700)
        old=stage/"original";old.mkdir(mode=0o700)
        for name in ("wp-admin","wp-includes"):
            assert_offline(site)
            dst=stage/(name+"-new")
            safe_copy_tree(core/name,dst,owner)
            current=root/name
            if current.is_symlink() or not current.is_dir():raise RuntimeError("unsafe core directory")
            os.rename(current,old/name)
            try:os.rename(dst,current)
            except BaseException:os.rename(old/name,current);raise
        for rel,md5 in sums.items():
            if "/" in rel or rel=="wp-config.php":continue
            src=core/rel;dst=root/rel
            if not src.is_file():continue
            if dst.is_symlink():raise RuntimeError("unexpected root symlink")
            temp=stage/(rel+".new")
            shutil.copyfile(src,temp);os.chown(temp,*owner);os.chmod(temp,0o644)
            os.replace(temp,dst)
        step("replace_packages")
        for i,(item,tree,digest,source) in enumerate(prepared):
            assert_offline(site)
            current=item["path"]
            if current.is_symlink() or not current.exists():raise RuntimeError("package path changed")
            new=stage/f"package-{i}-new";prior=old/f"package-{i}"
            if tree.is_file():
                shutil.copyfile(tree,new);os.chown(new,*owner);os.chmod(new,0o644)
                expected=sha(tree)
                os.rename(current,prior)
                try:os.rename(new,current)
                except BaseException:os.rename(prior,current);raise
                if sha(current)!=expected:raise RuntimeError("single file verification failed")
            else:
                expected=directory_hashes(tree);safe_copy_tree(tree,new,owner)
                os.rename(current,prior)
                try:os.rename(new,current)
                except BaseException:os.rename(prior,current);raise
                if directory_hashes(current)!=expected:raise RuntimeError("reinstalled package file verification failed")
                clean_packages.append(str(current.relative_to(root)))
            restored.append({"kind":item["kind"],"slug":item["slug"],"version":item["version"],"sha256":digest,"source":source})
            step("replace_packages",packages={"reinstalled":restored,"unresolved":blocked})
        assert_offline(site)
        step("verify")
        verify=verify_core(root,sums)
        scan=scan_code(root,sums,clean_packages,inc)
        anomalies=scan["findings"]
        first=min((f["mtime"] for f in initial_evidence),default=None)
        if first is None and anomalies:
            stamps=[]
            for f in anomalies:
                p=root/f["path"]
                try:stamps.append(int(p.stat().st_mtime))
                except OSError:pass
            if stamps:first=min(stamps)
        if first:
            correlated=evidence(c,host,100,first-3600,first+3600)
        else:correlated={"events":[],"limitations":["No confirmed first compromise timestamp from this run."]}
        origin={"verdict":"unconfirmed","earliest_candidate_mtime":first,"correlated_requests":correlated,"limitations":["File times can be altered.","Correlation is not attribution.","Historical data before collection may be absent."]}
        # Even an apparently clean file scan cannot validate accounts, private
        # code, vulnerabilities, credential rotation, or application health.
        blockers=["Review administrator identities, database findings and credentials.",
                  "Review installed versions for vulnerabilities and patch the entry point.",
                  "Run an isolated application/checkout test before reopening."]
        if blocked:blockers.append("Trusted sources are missing for one or more installed packages.")
        if verify or scan["finding_count"]:blockers.append("Unverified files or core differences remain.")
        step("awaiting_review",state="awaiting_review",isolated=True,core={"version":version,"locale":locale,"archive_sha256":core_digest,"verified":not verify,"mismatches":verify[:200]},
             packages={"reinstalled":restored,"unresolved":blocked},scan=scan,origin=origin,blockers=blockers,original_files_location=str(old))
    except BaseException as e:
        # Stay offline on partial failures. Never restore infected files or
        # restart automatically. Public recovery needs a separate verified plan.
        step("failed",state="failed",error=(str(e)[:240] or type(e).__name__))

def start(c,host,site_id):
    entry=validate_site(c,host,site_id)
    if not entry.get("recovery_enabled",False):raise RuntimeError("Recovery is not enabled by the hosting administrator; evidence remains available.")
    with WORK_LOCK:
        old=get_state(c,site_id)
        if old.get("state") not in ("idle",):
            raise RuntimeError("an incident already exists; review it before starting another")
        s={"state":"queued","stage":"queued","isolated":False,"site_id":site_id,"host":host,
           "incident_id":uuid.uuid4().hex,"created_at":now(),"updated_at":now()}
        atomic_json(state_path(c,site_id),s)
        threading.Thread(target=recovery,args=(c,host,site_id,s),daemon=True).start()
        return s

def serve(c):
    address=ipaddress.ip_address(c["bind"])
    if not address.is_private or address.is_unspecified:raise RuntimeError("agent must bind to a private, specific address")
    token=c["token"]
    if len(token)<48:raise RuntimeError("agent token is too short")
    class Handler(BaseHTTPRequestHandler):
        def log_message(self,*a):pass
        def reply(self,code,data):
            out=json.dumps(data,ensure_ascii=False).encode()
            self.send_response(code);self.send_header("Content-Type","application/json");self.send_header("Cache-Control","no-store");self.send_header("Content-Length",str(len(out)));self.end_headers();self.wfile.write(out)
        def auth(self):
            return hmac.compare_digest(self.headers.get("Authorization",""),"Bearer "+token)
        def do_GET(self):
            if not self.auth():return self.reply(401,{"error":"unauthorized"})
            q=urllib.parse.urlsplit(self.path);p=q.path.strip("/").split("/")
            if len(p)!=4 or p[:2]!=["v1","site"]:return self.reply(404,{"error":"unknown route"})
            try:
                host,site_id=p[2:];entry=validate_site(c,host,site_id)
                status=get_state(c,site_id)
                if status.get("state") not in ("idle","queued") and "container" in entry:
                    try:status["isolated"]=not docker_inspect(entry["container"])["State"]["Running"]
                    except Exception:status["isolated"]=False;status["isolation_check_error"]=True
                self.reply(200,{"agent_version":VERSION,"recovery_enabled":bool(entry.get("recovery_enabled",False)),"status":status,"evidence":evidence(c,host)})
            except ValueError:self.reply(404,{"error":"site not enrolled"})
            except Exception:self.reply(503,{"error":"evidence unavailable"})
        def do_POST(self):
            if not self.auth():return self.reply(401,{"error":"unauthorized"})
            p=urllib.parse.urlsplit(self.path).path.strip("/").split("/")
            if len(p)!=5 or p[:2]!=["v1","site"] or p[4]!="start":return self.reply(404,{"error":"unknown route"})
            try:
                n=int(self.headers.get("Content-Length","0"))
                if n<1 or n>1024:raise ValueError("invalid body")
                body=json.loads(self.rfile.read(n))
                if body!={"confirm":True}:raise ValueError("explicit confirmation required")
                self.reply(202,start(c,p[2],p[3]))
            except ValueError:self.reply(400,{"error":"invalid or unenrolled request"})
            except RuntimeError as e:self.reply(409,{"error":str(e)})
    # A crash never resumes a destructive sequence automatically.
    for entry in c.get("sites",{}).values():
        site_id=entry.get("site_id","")
        if not re.fullmatch(r"[A-Za-z0-9_-]{1,100}",site_id):continue
        s=get_state(c,site_id)
        if s.get("state") in ("queued","running"):
            s.update(state="interrupted",stage="interrupted",updated_at=now(),error="Agent restarted; verify isolation and snapshots manually.")
            atomic_json(state_path(c,site_id),s)
    ThreadingHTTPServer((str(address),int(c.get("port",18787))),Handler).serve_forever()

def main():
    os.umask(0o077)
    p=argparse.ArgumentParser();p.add_argument("--config",default="/etc/digiwp-incident/config.json");p.add_argument("action",choices=("collect","serve","status"));p.add_argument("--host")
    a=p.parse_args();c=config(a.config)
    if a.action=="collect":collect(c)
    elif a.action=="serve":serve(c)
    else:
        if not a.host or not HOST_RE.fullmatch(a.host):raise SystemExit("valid host required")
        print(json.dumps(evidence(c,a.host,10),ensure_ascii=False))

if __name__=="__main__":main()

