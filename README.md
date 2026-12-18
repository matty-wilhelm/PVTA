# PVTA stop boards

Live next-bus boards for PVTA stops at UMass Amherst, hosted on DreamHost:

| Site | URL | Stops |
|---|---|---|
| `morrill-stop/` | https://mattywilhelm.com/morrill-stop/ | 63 Morrill Science Center (Morrill side, northbound) · 64 Integrative Learning Center (ILC side, southbound) |
| `lot26-stop/` | https://mattywilhelm.com/lot26-stop/ | 49 Computer Science / Green Lot 26 (Lot 26 side) · 50 Computer Science (CS side) |

Add `?kiosk=1` to either URL for a full-screen wall display.

Each site folder is self-contained: `index.html` (the page), `api.php` (fetches and caches PVTA data; stops are set in `STOPS` at the top), `manifest.webmanifest`, `icon.svg` and `.htaccess`. Nothing runs in the background; PHP only runs when someone loads the page.

## Run locally (WSL)

```
sudo apt install php-cli php-curl     # once
php -S 127.0.0.1:8095                 # from the repo root
```
Then open http://127.0.0.1:8095/morrill-stop/ or http://127.0.0.1:8095/lot26-stop/ in your Windows browser. This uses PVTA's real live data.

## Deploy

```
export DH_SSH=youruser@yourserver.dreamhost.com   # once, e.g. in ~/.bashrc
./deploy.sh                 # both sites
./deploy.sh lot26-stop      # just one
```
`deploy.sh` copies the files with rsync (skipping the cache) and sets permissions to 644 for files and 755 for folders.

## Data

PVTA's Avail InfoPoint JSON API, `https://bustracker.pvta.com/InfoPoint/rest/`:

- `StopDepartures/Get/{stopId}`: upcoming departures with scheduled (`SDT`), estimated (`EDT`) and actual (`ADT`) times, written like `/Date(1797314631069-0500)/` (milliseconds since the Unix epoch, UTC). A filled-in `ADT` means the bus already left.
- `Routes/GetVisibleRoutes`: route short names and badge colours.

On the page:

- **Yellow, "live":** a GPS-based prediction for a tracked bus. **Grey, "sched":** the timetable only.
- PVTA often labels live predictions `Scheduled`, so a departure counts as live when the label says so or `EDT` differs from `SDT`. A tracked bus that's exactly on time shows as "sched".
- **"4 min late" / "2 min early":** `EDT` minus `SDT`, shown only when a bus is at least a minute off schedule. The countdown always uses `EDT`.

All visitors share one file cache, so PVTA gets at most one departures request per stop every 20 seconds. If PVTA fails, the last good data is served for up to 5 minutes.

Unofficial; not affiliated with PVTA.
