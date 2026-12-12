# Local dev stack

A throwaway RosarioSIS for building the Next portal. Separate from production:
its own compose project (`rosariosis-dev`), named volumes, ports bound to localhost.

```sh
docker compose -f dev/docker-compose.yml up -d --build
curl http://localhost:8095/InstallDatabase.php        # fresh volume only
python dev/seed.py | docker compose -f dev/docker-compose.yml exec -T db psql -q -U rosario -d rosariosis -v ON_ERROR_STOP=1
```

Then open http://localhost:8095 and log in as `teacher` / `teacher` (Dana Whitaker)
or `admin` / `admin`.

`seed.py` builds Lincoln High School: calendar with A/B days, grades 9-12,
141 students, six sections for the teacher (period 4 meets MWF only), a Q3
gradebook and February attendance. The sim date is set to Tue 2027-03-02 (Day B):
periods 1, 2 and Advisory have attendance taken, Geometry period 3 has 12 scores
left on Proof Worksheet 3, and the office has excused Layla Ibrahim.

Run it on a fresh install only. To start over:

```sh
docker compose -f dev/docker-compose.yml down -v
```

`plugins/Next` is mounted read-only into the container, so API edits apply
without a rebuild. Other add-ons need `up -d --build web`.

## Next API

```sh
J=/tmp/cj; B=http://localhost:8095
curl -s -c $J -b $J -o /dev/null $B/index.php
curl -s -c $J -b $J -o /dev/null -d 'USERNAME=teacher&PASSWORD=teacher' $B/index.php
curl -s -b $J "$B/plugins/Next/api.php?action=session"
curl -s -b $J "$B/plugins/Next/api.php?action=teaching-center&date=2027-03-02"
```
