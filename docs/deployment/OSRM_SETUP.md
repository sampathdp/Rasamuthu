# OSRM setup for GPS road matching (no Docker)

Road matching needs a routing server that the business controls. Nothing is sent to a third party. Without it the maps show raw GPS lines and everything else works as before.

OSRM is a Linux program. It cannot run on shared FTP hosting: it needs a small VPS or any Linux machine (2 GB RAM is enough for Sri Lanka) that the ERP server can reach.

## Install (Ubuntu 22.04 / 24.04)

```bash
sudo apt update && sudo apt install -y osrm-backend curl     # or build from https://github.com/Project-OSRM/osrm-backend
mkdir -p ~/osrm && cd ~/osrm
curl -L -o sri-lanka-latest.osm.pbf https://download.geofabrik.de/asia/sri-lanka-latest.osm.pbf
osrm-extract -p /usr/share/osrm/profiles/car.lua sri-lanka-latest.osm.pbf
osrm-partition sri-lanka-latest.osrm
osrm-customize sri-lanka-latest.osrm
osrm-routed --algorithm mld --max-matching-size 100 --ip 127.0.0.1 --port 5000 sri-lanka-latest.osrm
```

If the package or the profile path differs on your system, use the OSRM release binaries; the profile is `profiles/car.lua` in the OSRM source.

Run it as a service so it restarts:

```ini
# /etc/systemd/system/osrm.service
[Unit]
Description=OSRM routing (GPS road matching)
After=network.target

[Service]
User=osrm
WorkingDirectory=/home/osrm/osrm
ExecStart=/usr/bin/osrm-routed --algorithm mld --max-matching-size 100 --ip 127.0.0.1 --port 5000 sri-lanka-latest.osrm
Restart=always

[Install]
WantedBy=multi-user.target
```

`sudo systemctl enable --now osrm`. OSRM has no authentication: bind it to a private address or put it behind a firewall that allows only the ERP server. Refresh the map extract every few months.

## Connect the ERP

In the backend `.env`:

```
ERP_GPS_MATCH_PROVIDER=osrm
ERP_GPS_MATCH_URL=http://<osrm-private-address>:5000
```

The schedule `erp:gps-match-routes` (every 5 minutes) must be running (`php artisan schedule:run` from cron). Check it with `php artisan erp:gps-match-routes --days=1`: it prints matched / unmatched counts and `Provider unavailable: no`.

Older days are not processed by the schedule (it looks back 2 days). After connecting, run `php artisan erp:gps-match-routes --days=30` once to fill them in.

## Tracking gaps

Where the phone recorded nothing for a while, there is nothing to match. For two consecutive points not covered by a match, the ERP asks OSRM for the road route between them, stores it in `gps_route_links`, and draws it in light blue. It is an estimate: the representative may have used another road. Routes that are a long detour or would need more than 120 km/h are rejected, and the straight dashed line stays.

## Data and privacy

Per request the ERP sends up to 100 points: coordinates, timestamps and accuracy. For gaps it sends only the two positions. No names or ids. OSRM keeps nothing. Matched geometry is stored in `gps_route_matches` and `gps_route_links` and can be deleted and rebuilt at any time; raw points are never modified.

## Tuning (env)

`ERP_GPS_MATCH_MIN_CONFIDENCE` (0.5), `ERP_GPS_MATCH_MIN_COVERAGE` (0.7), `ERP_GPS_MATCH_GAP_SECONDS` (600), `ERP_GPS_MATCH_SETTLE_SECONDS` (600), `ERP_GPS_MATCH_MAX_POINTS` (100, must not exceed `--max-matching-size`). Tune only after comparing results with real drives.
