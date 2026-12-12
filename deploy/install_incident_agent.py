#!/usr/bin/env python3
"""Install systemd units after a hosting administrator provisions private config.
No hostnames, credentials, Docker names or site IDs are embedded in this installer.
"""
import os, json
from pathlib import Path
os.umask(0o077)
p=Path('/etc/digiwp-incident/config.json')
if p.is_symlink() or p.stat().st_uid != 0 or p.stat().st_mode & 0o077:
    raise SystemExit('A root-owned 0600 config.json is required')
c=json.loads(p.read_text())
if not Path('/opt/digiwp-incident/incident_agent.py').is_file():
    raise SystemExit('Install incident_agent.py in /opt/digiwp-incident first')
units={
'digiwp-incident-collector.service':'''[Unit]
Description=DigiWP forensic access and file metadata collector
After=docker.service
[Service]
Type=oneshot
User=root
UMask=0077
Nice=10
IOSchedulingClass=idle
ExecStart=/usr/bin/python3 /opt/digiwp-incident/incident_agent.py collect
TimeoutStartSec=900
''',
'digiwp-incident-collector.timer':'''[Unit]
Description=Preserve DigiWP security metadata independently of WordPress
[Timer]
OnBootSec=30
OnUnitInactiveSec=60
AccuracySec=10
Persistent=true
[Install]
WantedBy=timers.target
''',
'digiwp-incident-agent.service':'''[Unit]
Description=DigiWP private host incident agent
After=docker.service network-online.target
Wants=network-online.target
[Service]
Type=simple
User=root
UMask=0077
ExecStart=/usr/bin/python3 /opt/digiwp-incident/incident_agent.py serve
Restart=on-failure
RestartSec=5
[Install]
WantedBy=multi-user.target
'''}
for name,content in units.items():Path('/etc/systemd/system',name).write_text(content)
print('Incident agent systemd units installed')
