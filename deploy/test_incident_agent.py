import importlib.util
import tempfile
import unittest
import json
import zipfile
import os
from pathlib import Path
from unittest import mock
import time
import gzip
spec=importlib.util.spec_from_file_location("agent",Path(__file__).with_name("incident_agent.py"))
a=importlib.util.module_from_spec(spec);spec.loader.exec_module(a)
class AgentTests(unittest.TestCase):
    def setUp(self):
        self.tmp=tempfile.TemporaryDirectory()
        self.base=Path(self.tmp.name)
        self.c={"base":self.base,"proxy_log":str(self.base/"access.log"),"sites":{"demo.example.com":{"site_id":"s1","root":str(self.base/"web"),"recovery_enabled":False}}}
    def tearDown(self):self.tmp.cleanup()
    def line(self,path,host="demo.example.com",method="POST"):
        return json.dumps({"StartUTC":a.now(),"RequestHost":host,"RequestMethod":method,"RequestPath":path,"DownstreamStatus":200,"ClientHost":"192.0.2.5","RequestCount":3,"Authorization":"private", "Cookie":"private"})
    def test_redact_and_scope(self):
        e=a.event_from_line(self.line("/wp-login.php?password=secret"),set())
        self.assertEqual(e[5],"/wp-login.php")
        self.assertNotIn("secret",str(e));self.assertNotIn("private",str(e))
        self.assertIsNone(a.event_from_line(self.line("/payments","other.example.com"),set()))
    def test_rotation_dedupe(self):
        p=Path(self.c["proxy_log"]);raw=self.line("/wp-admin/install.php")+"\n";p.write_text(raw)
        with a.db(self.c) as con:
            a.collect_http(self.c,con);a.collect_http(self.c,con)
            with gzip.open(str(p)+".1.gz","wt") as out:out.write(raw)
            a.collect_http(self.c,con)
            self.assertEqual(con.execute("SELECT count(*) FROM events").fetchone()[0],1)
    def test_file_changes(self):
        root=self.base/"web";root.mkdir();(root/"index.php").write_text("<?php echo 1;")
        with a.db(self.c) as con:
            a.file_changes(self.c,con)
            (root/"index.php").write_text("<?php echo 12345;")
            a.file_changes(self.c,con)
            self.assertEqual(con.execute("SELECT count(*) FROM events WHERE kind='file'").fetchone()[0],1)
    def test_zip_traversal(self):
        z=self.base/"bad.zip"
        with zipfile.ZipFile(z,"w") as f:f.writestr("wordpress/../../escape.php","x")
        with self.assertRaises(RuntimeError):a.unpack(z,self.base/"extract","wordpress")
        self.assertFalse((self.base/"escape.php").exists())
    def test_zip_valid(self):
        z=self.base/"ok.zip"
        with zipfile.ZipFile(z,"w") as f:f.writestr("wordpress/index.php","<?php echo 1;")
        tree=a.unpack(z,self.base/"extract","wordpress");self.assertTrue((tree/"index.php").exists())
    def test_allowlist(self):
        self.assertEqual(a.validate_site(self.c,"demo.example.com","s1")["site_id"],"s1")
        with self.assertRaises(ValueError):a.validate_site(self.c,"demo.example.com","s2")
        with self.assertRaises(ValueError):a.state_path(self.c,"../../escape")
    def test_untrusted_url(self):
        for u in ("http://wordpress.org/x","https://wordpress.org.attacker.test/x","https://wordpress.org@evil.test/x"):
            with self.assertRaises(RuntimeError):a.official_url(u)
    def test_no_unverified_restart(self):
        self.assertNotIn("docker\",\"start",Path(a.__file__).read_text())
    def test_disabled_recovery(self):
        with self.assertRaises(RuntimeError):a.start(self.c,"demo.example.com","s1")
    def test_fail_closed(self):
        self.c["sites"]["demo.example.com"]["recovery_enabled"]=True
        s={"incident_id":"fixture","site_id":"s1","state":"queued","isolated":False}
        with mock.patch.object(a,"validate_host_layout",side_effect=RuntimeError("shared volume")):
            a.recovery(self.c,"demo.example.com","s1",s)
        self.assertEqual(a.get_state(self.c,"s1")["state"],"failed")
    def test_simulated_recovery_preserves_and_replaces(self):
        import hashlib
        root=self.base/"web"; root.mkdir()
        (root/"wp-admin").mkdir();(root/"wp-includes").mkdir()
        (root/"wp-content/plugins/example").mkdir(parents=True)
        (root/"wp-content/themes/exampletheme").mkdir(parents=True)
        (root/"wp-content/uploads").mkdir(parents=True)
        (root/"wp-content/uploads/photo.txt").write_text("keep original media")
        (root/"wp-admin/index.php").write_text("modified core fixture")
        (root/"wp-includes/version.php").write_text("<?php $wp_version = '1.2.3';")
        (root/"wp-settings.php").write_text("settings fixture")
        (root/"wp-content/plugins/example/main.php").write_text("<?php /* Plugin Name: Example */\n * Version: 1.0")
        (root/"wp-content/plugins/example/extra.php").write_text("<?php /* extra */")
        (root/"wp-content/themes/exampletheme/style.css").write_text("/* Theme Name: Exampletheme\nVersion: 1.0\n*/")
        (root/"wp-config.php").write_text("<?php /* local config */")
        known=root/"fixture.php";known.write_text("<?php /* inert digest fixture */")
        digest=a.sha(known)
        clean_core=self.base/"clean-core"; (clean_core/"wp-admin").mkdir(parents=True)
        (clean_core/"wp-includes").mkdir()
        for rel,body in {"wp-admin/index.php":"official fixture","wp-includes/version.php":"<?php $wp_version = '1.2.3';","wp-settings.php":"settings fixture"}.items():
            (clean_core/rel).write_text(body)
        manifest={rel:a.sha(clean_core/rel,"md5") for rel in ("wp-admin/index.php","wp-includes/version.php","wp-settings.php")}
        pkg=self.base/"clean-plugin";pkg.mkdir();(pkg/"main.php").write_text("<?php /* trusted plugin fixture */")
        theme=self.base/"clean-theme";theme.mkdir();(theme/"style.css").write_text("/* trusted theme */")
        self.c["sites"]["demo.example.com"].update(container="webfixture",database="dbfixture",recovery_enabled=True)
        state={"incident_id":"fixture","site_id":"s1","host":"demo.example.com","state":"queued","isolated":False}
        packages=[{"kind":"plugin","slug":"example","version":"1.0","path":root/"wp-content/plugins/example","reason":""},
                  {"kind":"theme","slug":"exampletheme","version":"1.0","path":root/"wp-content/themes/exampletheme","reason":""}]
        def source(item,work,site):
            return (pkg if item["kind"]=="plugin" else theme,"a"*64,"fixture source")
        with mock.patch.object(a,"validate_host_layout",return_value=(root,{"HostConfig":{}})), \
             mock.patch.object(a,"run"),mock.patch.object(a,"docker_inspect",return_value={"State":{"Running":False}}), \
             mock.patch.object(a,"snapshot",return_value={"verified_archive_read":True}), \
             mock.patch.object(a,"db_audit",return_value={"administrator_review":True}), \
             mock.patch.object(a,"core_manifest",return_value=manifest),mock.patch.object(a,"download",return_value="b"*64), \
             mock.patch.object(a,"unpack",return_value=clean_core),mock.patch.object(a,"package_inventory",return_value=packages), \
             mock.patch.object(a,"package_source",side_effect=source),mock.patch.object(a,"KNOWN",{digest}), \
             mock.patch.object(os,"chown"):
            a.recovery(self.c,"demo.example.com","s1",state)
        result=a.get_state(self.c,"s1")
        self.assertEqual(result["state"],"awaiting_review",result.get("error"))
        self.assertTrue(result["isolated"])
        self.assertTrue(result["core"]["verified"])
        self.assertEqual(len(result["packages"]["reinstalled"]),2)
        self.assertFalse((root/"wp-content/plugins/example/extra.php").exists())
        self.assertFalse(known.exists())
        self.assertEqual((root/"wp-content/uploads/photo.txt").read_text(),"keep original media")
        self.assertTrue(result["blockers"])
    def test_archive_and_query_historical_events(self):
        import datetime as dt
        t=int(time.time())//3600*3600
        host="demo.example.com"
        rows=[("fp"+str(i),t-3600+i,host,"http","POST","/wp-login.php",200,"192.0.2.5","{}") for i in range(10)]
        hot=("hot",t+1,host,"file",None,"wp-content/test.php",None,None,"{}")
        with a.db(self.c) as con:
            con.executemany("INSERT INTO events VALUES(?,?,?,?,?,?,?,?,?)",rows+[hot])
            con.commit()
            out=a.archive_events(self.c,con,t+10)
            self.assertEqual(out["archived"],10)
            self.assertEqual(con.execute("SELECT count(*) FROM events").fetchone()[0],1)
            rec=con.execute("SELECT * FROM archive_chunks").fetchone()
            self.assertEqual(a.read_archive(self.c,rec),rows)
            self.assertEqual(a.archive_path(self.c,rec[0]).stat().st_mode&0o077,0)
            self.assertEqual(a.archive_events(self.c,con,t+10)["archived"],0)
        result=a.evidence(self.c,host,20)
        self.assertEqual(result["total"],11)
        self.assertEqual(result["storage"]["archived_events"],10)
        self.assertEqual(result["events"][0]["kind"],"file")
        old=a.evidence(self.c,host,20,t-3600,t-3591)
        self.assertEqual(len(old["events"]),10)
        self.assertEqual(old["events"][0]["path"],"/wp-login.php")
    def test_archive_replayed_rotated_log(self):
        import datetime as dt
        t=int(time.time())//3600*3600
        raw=json.loads(self.line("/wp-login.php?password=private"))
        raw["StartUTC"]=dt.datetime.fromtimestamp(t-20,dt.timezone.utc).isoformat()
        line=json.dumps(raw)+"\n";p=Path(self.c["proxy_log"])
        p.write_text(line)
        with a.db(self.c) as con:
            a.collect_http(self.c,con)
            self.assertEqual(a.archive_events(self.c,con,t+1)["archived"],1)
            with gzip.open(str(p)+".1.gz","wt") as out:out.write(line)
            a.collect_http(self.c,con)
            self.assertEqual(con.execute("SELECT count(*) FROM events").fetchone()[0],0)
            self.assertEqual(con.execute("SELECT sum(count) FROM archive_chunks").fetchone()[0],1)
    def test_archive_write_failure_keeps_rows(self):
        t=int(time.time())//3600*3600
        row=("fp",t-5,"demo.example.com","http","POST","/wp-login.php",200,"192.0.2.5","{}")
        with a.db(self.c) as con:
            con.execute("INSERT INTO events VALUES(?,?,?,?,?,?,?,?,?)",row);con.commit()
            with mock.patch.object(a,"write_archive",side_effect=OSError("disk full")):
                with self.assertRaises(OSError):a.archive_events(self.c,con,t+10)
            self.assertEqual(con.execute("SELECT count(*) FROM events").fetchone()[0],1)
            self.assertEqual(con.execute("SELECT count(*) FROM archive_chunks").fetchone()[0],0)
    def test_archive_corruption_not_reported_as_clean(self):
        t=int(time.time())//3600*3600
        row=("fp",t-5,"demo.example.com","http","POST","/wp-login.php",200,"192.0.2.5","{}")
        with a.db(self.c) as con:
            con.execute("INSERT INTO events VALUES(?,?,?,?,?,?,?,?,?)",row);con.commit()
            a.archive_events(self.c,con,t+10)
            rec=con.execute("SELECT * FROM archive_chunks").fetchone()
        p=a.archive_path(self.c,rec[0]);p.write_bytes(b"not gzip")
        with self.assertRaises(RuntimeError):a.evidence(self.c,"demo.example.com")
    def test_archive_retention(self):
        t=int(time.time())//3600*3600
        row=("fp",t-5,"demo.example.com","http","POST","/wp-login.php",200,"192.0.2.5","{}")
        with a.db(self.c) as con:
            con.execute("INSERT INTO events VALUES(?,?,?,?,?,?,?,?,?)",row);con.commit()
            a.archive_events(self.c,con,t+10)
            name=con.execute("SELECT name FROM archive_chunks").fetchone()[0]
            a.archive_events(self.c,con,t+(a.RETENTION_DAYS+1)*86400)
            self.assertEqual(con.execute("SELECT count(*) FROM archive_chunks").fetchone()[0],0)
            self.assertFalse(a.archive_path(self.c,name).exists())

if __name__=="__main__":unittest.main(verbosity=2)

