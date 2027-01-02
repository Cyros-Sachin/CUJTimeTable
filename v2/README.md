# CUJ Exam Date Sheet Automation System (PHP stack)

Same product as the Next.js/Express build in the repo root, rebuilt on **PHP 8.3 + MySQL 8
+ Docker**, no framework — a small hand-written MVC-lite (router, controllers, services,
PHP view templates) plus server-rendered Bootstrap pages with vanilla ES-module JavaScript
calling the JSON API.

## Architecture

```
db/            MySQL schema + seed data (db/schema.sql) — identical schema to the main stack
public/        Apache DocumentRoot: index.php front controller + CSS/JS assets
src/
  Core/        Router, Request, Response, Db (PDO), Session, Auth, Csrf, Validator, View
  Controllers/ One per resource area (Auth, Meta, Dashboard, Entry, Upload, DateSheet, Consolidated, Admin, Staff, Duty, Page)
  Services/    Business logic — EntryService, ClashService, RefNumberService, PdfService (mPDF),
               ExcelService (PhpSpreadsheet), UploadService, AuditService, DutyService (invigilation
               rotation), DutyExportService
src/Core/Pages.php   The list of screens: address, menu place, title, explanation, view, script.
               Add a screen here and it appears in the menu (and gets its route).
views/         PHP templates: shared layout + one template per screen, plus views/pdf/* for mPDF
resources/fonts/  Noto Sans Devanagari, copied in at image build time
storage/       Runtime-writable: tmp, pdf, uploads, sessions, branding (Docker volume)
```

One container (`app`, PHP 8.3 + Apache) + one `db` container (MySQL 8). The browser only
ever talks to `app` on `APP_PORT`.

## Prerequisites

- Docker Desktop (or Docker Engine + Compose v2). No local PHP/MySQL needed.

## Quick start

```bash
cp .env.example .env
docker compose up --build -d
# open http://localhost:8090  (login with ADMIN_EMAIL / ADMIN_PASSWORD from .env)
```

First boot seeds the database automatically (idempotent — re-running `docker compose up`
never duplicates seed data). You'll be forced to change the admin password on first login.

> **Ports differ from the main stack on purpose.** This PHP build defaults to `8090` (app),
> `8091` (phpMyAdmin) and `3307` (MySQL) so it can run side-by-side with the Next.js/Express
> stack in the repo root (which uses 8080/8081/3306) without clashing. Change them in `.env`
> if you'd rather run this one alone on the standard ports.

### Default login

| Field | Value (from `.env.example`) |
|---|---|
| Email | `examcell@cuj.local` |
| Password | `ChangeMe#12345` |
| Role | Exam Cell Incharge (`EXAM_CELL`) |

If `SEED_DEMO_USERS=true` (default), one demo `DEPT_COORDINATOR` is also seeded per seeded
department (`coordinator.cmb@cuj.local`, `coordinator.csit@cuj.local`), same password,
forced to change it on first login.

## Environment variables (`.env`)

| Variable | Default | Purpose |
|---|---|---|
| `APP_PORT` | `8090` | Host port the app is exposed on |
| `APP_ENV` | `production` | Informational; does not change PHP's `display_errors` (always off — see `docker/php.ini`) |
| `APP_URL` | `http://localhost:8090` | Informational base URL |
| `COOKIE_SECURE` | `false` | Set `true` once served over HTTPS (adds `Secure` to the session cookie) |
| `DB_NAME` | `cuj_datesheet` | Must stay `cuj_datesheet` — `db/schema.sql` creates and selects that database |
| `DB_USER` / `DB_PASSWORD` | `cuj_app` / `change_me_app_password` | App DB credentials — change before real use |
| `DB_ROOT_PASSWORD` | `change_me_root_password` | MySQL root password — change before real use |
| `DB_HOST_PORT` | `3307` | Host port MySQL is published on (for a local client) |
| `ADMIN_NAME` / `ADMIN_EMAIL` / `ADMIN_PASSWORD` | see above | Seeded Exam Cell account (only created if no users exist yet) |
| `SEED_DEMO_USERS` | `true` | Seed one demo coordinator per seeded department |
| `REF_SEQ_START` | `3000` | Starting sequence number for `CUJ/Exam/Datesheet/<year>/<seq>` reference numbers |

## Password-reset emails

The admin's **Reset password** button generates a new temporary password and emails it to the
coordinator (the dialog still shows it, with a show/hide eye and copy button, as a fallback).
Set the `SMTP_*` / `MAIL_FROM` / `APP_URL` variables in `.env` to enable sending; with `SMTP_HOST`
empty the reset still works but no email goes out. To try it locally:
`docker compose --profile tools up -d mailpit`, set `SMTP_HOST=mailpit`, `SMTP_PORT=1025`,
`SMTP_SECURE=none`, and open the inbox at http://localhost:8026.

## Invigilation duties

Exam Cell only. **Admin > Duty Staff** holds the people duties rotate over (employee code, name,
optional department / designation / email / phone; add one by one or import the Excel template).
**Invigilation Duties** (sidebar) builds one roster per exam cycle from that cycle's date sheet:

- **Slots** are every date + time slot that has at least one exam.
- **Seating allotment** (room-wise duties): upload the seating Excel (*Seating template* on the page,
  pre-filled with what is saved: Date, Session, Room / Class, Students) or click *Seating* on a session to
  type it in. Every room / class then gets 1 teacher, or 2 if it seats more than 35 (all three numbers are
  in Rotation settings), and each invigilator is posted to a room. Uploading replaces the seating only for
  the sessions in the file, so it can be uploaded day by day; seated vs. registered student counts are
  compared and reported.
- Sessions **without seating** fall back to `max(minimum per slot, ceil(students / students per
  invigilator))`; change the number in the table to override it. Reserves per slot come from the settings.
- **Rotation** is a least-recently-assigned cyclic queue: slots are filled in date/time order from the
  front of the queue and the people picked go to the back. Anyone skipped (marked unavailable, daily
  limit reached, or their own department has a paper in that slot when that option is on) keeps their
  place at the front, so they get the next duty they can take. Duty counts therefore stay within one
  of each other unless constraints prevent it. The starting order puts staff with the fewest duties in
  earlier *published* rosters first, so the rotation continues across exam cycles.
- **Departments in the rotation** (optional, Rotation settings): tick departments to have the rotation pick
  only their teachers ("No department" covers staff without one). Nothing ticked = every department.
  Manual add / replace / swap are not limited by it.
- **Manual edits**: add, replace, swap or remove from a duty's menu. A soft conflict (unavailable,
  over the daily limit, own-department paper) asks for confirmation; being on duty twice in one slot
  is refused. Manual duties are kept when the rotation is regenerated.
- **Publish** locks the roster (no regenerate or edits until unpublished) and removes the DRAFT
  watermark from the PDFs.
- **Exports**: Excel (duty chart, one row per duty, per-staff summary), the duty chart PDF and duty
  letters PDF (one page per person, or one person from the load table). The PDF serial/note dialog works
  as for date sheets.
- **Email duty letters** (published roster + SMTP configured): *Email duty letters* above the load table
  sends each person their own letter as a PDF attachment, with their duties listed in the email. Choose
  "only not sent / failed / changed" or everyone; the page sends one by one with a progress bar and can
  be stopped. The *Letter email* column shows Not sent / Sent (time) / Failed (hover for the error) /
  Changed since sent (their duties changed after the email — send again) / No email. The send icon on a
  row emails just that person. Every attempt is logged in `duty_letter_emails`.
- **Remuneration** tab (published roster + SMTP configured): staff whose duties are all over (every
  session has ended) can be emailed their own "Remuneration for Invigilation Duties" PDF in one go, filled in
  from the roster at Rs. 350 per duty (`DutyRemunerationService::RATE`); only the PAN and the signature
  are left blank. Untick anyone who was absent; *Count reserve duties* decides whether reserve duties are
  paid. Every attempt is logged in `duty_remuneration_emails`.

The "own department" option is strict: if most departments have papers in most sessions, the eligible
pool per slot gets small and the page reports unfilled duties.

Tables come from `db/migrations/005_invigilation_duties.sql` and `006_duty_seating_rooms.sql` (applied automatically on start).

## Rooms, seating capacity and automatic seating

Exam Cell only.

- **Admin > Rooms & Capacity** is the master list of examination rooms: centre (building), floor, room / class,
  desks, seats per desk and seating capacity (blank = desks x seats per desk; for mixed desks give the total
  desks and capacity and leave seats per desk blank). Add rooms one by one, or upload the Excel: the
  template, or the old *Seating Capacity* sheet as it is (Building / Floor / Room / Qtr / Desk Capacity
  "32 * 2 = 64" / Seating Capacity; blank Building / Floor carry down; a row with only "6 * 3 = 18" adds
  those desks to the room above; a room name repeated on another floor gets the department added).
  Rows are matched on Centre + Room, so re-uploading updates rooms. *Order* is the order rooms are filled.
- **Desk rows** (optional, per room): the rows of desks front to back, each with its own desks and seats per
  desk, e.g. B2 = 7x2, 7x2, 8x2, 8x2 (Excel column *Rows Layout*: `2x7x2, 2x8x2`; rows x desks x seats, or
  desks x seats per row). The room editor builds them row by row with a picture of the room; desks, seats per
  desk and capacity come from the rows. Rooms without rows are treated as one block of their totals.
  *Students to seat* (Excel: *Seating Capacity* lower than the rows' seats) seats fewer students than the
  room has seats, e.g. 24 of 42: one seat on every desk first, then seats placed so that as few students
  as possible sit next to each other. The rows stand side by side, so the last seat of a desk counts as next
  to the first seat of the same desk in the next row (24 in 6x2 + 6x3 + 6x2: A_ | A_C | _B, nobody adjacent).
  Clicking seats in the room picture picks them by hand instead (stored in `seat_mask`, migration 024;
  capacity = the seats picked; cleared when the rows change; *Back to automatic* undoes it).
- **Invigilation Duties > Seating** tab, per exam cycle: tick the rooms to use (by centre or one by one) and
  save, then **Preview** / **Allot & save seating** (every session, or only sessions without seating).
  Rules (`SeatAllotter`): a class gets its rooms and seats once and keeps them for all its papers (the
  largest session is planned first; classes with a common paper on any day are kept apart from the start; the
  preview lists a class that has to move). A class is seated continuously, seat after seat and room after room, until it is
  over; another class starts only then, or on seats the class cannot use. All students of a department sit
  in one centre (the same one every session where it fits); when the ticked rooms cannot take every
  department whole, whole classes are kept together first and the preview lists the split. Students of one
  paper never sit side by side at a desk unless a seat kept empty lies between them (a 3-seat desk used
  as A _ C); students that do not fit are
  listed per session. The result is the normal seating (same as uploading the seating Excel), so the
  *Seating template* download shows it for checking / editing, and the rotation posts teachers room-wise.

- **Re-appear papers**, per exam cycle (Seating tab, `duty_rosters.reappear_with_regular`, migration 026): *Separate*
  (default: own centre, duties by hand, not seated) or *Along with regular*: they join the ordinary session and are
  seated after the regular classes on the free seats, by the same rules, without moving a regular student. In the
  seating each paper is a programme "X (Re-appear CODE)". Their rolls are uploaded with Exam Type = Re-appear;
  without a Course Code the student is seated for every re-appear paper of the programme + semester; the preview lists students with two papers in one session. A re-appear student (by roll number, so upload the lists before allotting)
  keeps one seat for all papers. Seating notices give them sheets of their own. The seats are saved in
  `duty_rooms.seat_map` (migration 027).

Tables: `exam_rooms` (desk rows in `layout`, migration 023), `exam_cycle_rooms` (`db/migrations/022_exam_rooms.sql`).

## Seating plan with roll numbers, and seating capacity by session

**Duties > Seating plan** (after the seating is allotted or uploaded):

- **Roll lists** (right): download the template (its *Programmes* sheet lists the programme names of
  the date sheet), fill one row per student (Programme, Semester, Roll No, optional Name, optional
  Course Code) or one row per range (`25BOT001-25BOT045`), and upload. Uploading a programme +
  semester replaces its list. A list with a Course Code is used only for that paper (electives); in a
  session where it is used, the programme's full list skips those students for its other papers.
- **Seating plan PDF**: a notice per room (`views/pdf/seat-notice.php`), landscape: title, centre, room,
  classes, ROW blocks with the roll number on every seat, and the room name in large letters. Sessions in
  which the room has the same students on the same seats share one sheet; no dates are printed, only
  the day number (Day II) on sheets of a single day or when a room has several sheets. Both PDFs are ordered by centre.
- **Detailed PDF**: one page per room per session, the room drawn as in Admin > Rooms & Capacity
  (ROW blocks, a column per seat, a line per desk, front at the top) with the roll number on every
  seat, a colour + letter per programme, column totals, a table of programmes / papers / roll ranges
  with an *Absent* column, and invigilator signature lines. Choose date, session, centre or room.
  Seats are filled as in the allotment, class after class;
  each programme's list runs on from room to room in
  the session's room order. Without a list (or when it runs out) a seat shows a serial number such as
  `MAHIN1-03`. Rooms not in Admin > Rooms & Capacity are drawn one seat per desk, ten desks a row.
  Rooms with more than 9 seat columns print landscape.
- **Seating capacity by session (Excel)**: one sheet per date + session in the old Seating Capacity
  layout (S.no., Building, Floor, Room / Qtr, Desk Capacity `30 * 2 = 60`, Seating Capacity, Students,
  Alloted to one column per programme, Papers, totals) and a Summary sheet linking to each session.

Table: `exam_roll_numbers` (`db/migrations/025_exam_roll_numbers.sql`).

## Common operations

**Back up the database:**
```bash
docker compose exec db mysqldump -u root -p"$DB_ROOT_PASSWORD" cuj_datesheet > backup.sql
```

**Restore it:**
```bash
docker compose exec -T db mysql -u root -p"$DB_ROOT_PASSWORD" cuj_datesheet < backup.sql
```

**Change the exposed port:** edit `APP_PORT` in `.env`, then `docker compose up -d`.

**Rebuild after code changes:**
```bash
docker compose up --build -d
```

**Full reset (wipes the database):**
```bash
docker compose down -v
docker compose up --build -d
```

**phpMyAdmin (optional, for inspecting the database):**
```bash
docker compose --profile tools up -d phpmyadmin
# open http://localhost:8091
```

## Troubleshooting

- **Port already in use** — change `APP_PORT` (or `DB_HOST_PORT` / phpMyAdmin's `8091`) in
  `.env` and re-run `docker compose up -d`.
- **App container unhealthy / "DB not ready"** — `docker/entrypoint.sh` runs `bin/seed.php`
  before Apache starts, and `Db::waitForConnection()` retries up to 30 times (2s apart); a
  cold MySQL first-init can take ~20-30s. Check `docker compose logs db` and
  `docker compose logs app`.
- **Hindi text renders as broken glyphs/boxes in the PDF** — shouldn't happen: the
  `Dockerfile` build fails outright (`test -f resources/fonts/LohitDevanagari-Regular.ttf`)
  if the font isn't found at the expected `fonts-lohit-deva` path. If you see broken glyphs
  anyway, rebuild from scratch (`docker compose build --no-cache app`); if the font package
  layout changed upstream, run `fc-list | grep -i devanagari` inside the image and adjust
  the `cp` line in the `Dockerfile`. (See "Notes on this stack" below for why this build
  uses Lohit Devanagari rather than Noto Sans Devanagari for the PDF specifically.)
- **Login works but every other request returns 401** — cookies are scoped to the `app`
  container's origin; make sure you're hitting the published port, not container-internal
  addresses.
- **"PASSWORD_CHANGE_REQUIRED" on every API call** — expected for freshly seeded accounts;
  visit `/change-password` (or let the forced-password-change page handle it) once.
- **CSRF errors (`403 FORBIDDEN`) on POST/PUT/DELETE** — the session must have loaded the
  page first (the CSRF token lives in `<meta name="csrf-token">`, printed server-side); a
  stale tab open from before a session reset will need a reload.

## Notes on this stack vs. the Next.js/Express one

- No JS framework: `views/*.php` render server-side HTML shells; `public/assets/js/*.js`
  (vanilla ES modules) fetch `/api/*` and hydrate the page, mirroring the React version's
  screens with Bootstrap 5 components instead.
- Sessions replace JWT: PHP's native session (`storage/sessions`, cookie `cuj_session`)
  carries the logged-in user id; `Auth::user()` re-reads the user row from the DB on every
  request, same as the Node stack's JWT-verify-then-reload pattern.
- PDF generation uses **mPDF** (not Puppeteer/Chromium) — HTML/CSS is intentionally
  table-based (`views/pdf/*.php`) since mPDF's CSS support is more limited than a real
  browser engine; Devanagari shaping is handled via mPDF's `useOTL` font flag.
- **Devanagari PDF font is Lohit Devanagari, not Noto Sans Devanagari** — this was tested
  against the original spec's `fonts-noto-core` + mPDF combination and it does not work:
  the Debian-packaged Noto Sans Devanagari sends mPDF 8.3.1's OpenType-shaping parser into
  an infinite loop (fatal memory exhaustion), and a fresh copy of the current Noto Sans
  Devanagari straight from Google's font repo fails with "GPOS Lookup Type 5, Format 3 not
  supported" — both are real incompatibilities between this font family's modern OpenType
  tables and mPDF's older shaping engine, not a packaging or path issue. Lohit Devanagari
  (`fonts-lohit-deva`) uses simpler, older-style tables mPDF parses correctly, and still
  shapes Devanagari conjuncts correctly (verified: `जम्मू केंद्रीय विश्वविद्यालय` renders
  with the `श्व` conjunct intact in the generated PDF). This substitution is PDF-only — the
  web UI (`views/layout.php`, `views/login.php`) still loads real Noto Sans Devanagari from
  Google Fonts for on-screen Hindi text, since browsers' OTL engines handle it fine.
- Excel generation uses **PhpSpreadsheet** (not ExcelJS) — same workbook shape (Consolidated
  / Day-wise Summary / one sheet per department, template with data-validation dropdowns).
- `public/assets/vendor/` is reserved as the spec's documented offline-fallback location for
  Bootstrap/Bootstrap Icons/Flatpickr; the shipped pages load pinned versions from jsDelivr
  by default. Swapping to fully offline assets means downloading those three libraries into
  that folder and repointing the `<link>`/`<script>` tags in `views/layout.php` and
  `views/login.php` — not done here since it's a non-functional, no-network-required nicety
  rather than something the acceptance tests depend on.
