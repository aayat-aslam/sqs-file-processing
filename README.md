# SQS File Processing

A Laravel 13 + React application that uploads files to **Amazon S3** and processes them in the background through a **queue** (Amazon SQS or the database queue). It is designed so that a file is **never lost and never processed twice**, even when requests are retried, workers crash, or the queue delivers the same message more than once.

![Dashboard showing upload card, status totals and the file list with thumbnails](docs/images/dashboard.png)

*The dashboard at http://localhost:5173: drag-and-drop upload, live status totals, image thumbnails, and download, retry and delete actions. (Shown with sample data.)*

---

## Table of contents

1. [What the project does](#what-the-project-does)
2. [How it works](#how-it-works)
3. [Tech stack](#tech-stack)
4. [Project structure](#project-structure)
5. [Prerequisites](#prerequisites)
6. [AWS setup](#aws-setup)
7. [Quick start with Docker (recommended)](#quick-start-with-docker-recommended)
8. [Running without Docker](#running-without-docker)
9. [Running the frontend](#running-the-frontend)
10. [Background processes: queue worker and scheduler](#background-processes-queue-worker-and-scheduler)
11. [Environment variables](#environment-variables)
12. [API reference](#api-reference)
13. [Running tests](#running-tests)
14. [Everyday commands](#everyday-commands)
15. [Troubleshooting](#troubleshooting)

---

## What the project does

1. A user picks a file (up to 10 MB) in the React app and uploads it.
2. The API stores the original file in S3 and records it in the database with status `pending`.
3. A background worker picks the file up, processes it, and writes the result back to S3.
4. The file's status moves to `completed`, and the user can download the result through a temporary signed S3 link.
5. If processing keeps failing, the file is marked `failed` and the user can click **Retry**.

The processing step in [`ProcessFileJob`](app/Jobs/ProcessFileJob.php) is an example: it reads the file and writes a small text report. Replace `processFile()` with real work (thumbnails, parsing, virus scanning, and so on).

### Reliability features

| Problem | How the project handles it |
|---|---|
| The browser retries an upload (timeout, double click, page reload) | Each upload sends an `Idempotency-Key` header (a UUID). The same key returns the existing file instead of creating a duplicate. Reusing a key with a *different* file returns `409`. |
| The database write fails after the file reached S3 | The uploaded S3 object is deleted, so no orphan files are left behind. |
| The app crashes between saving the file and queuing the job | **Transactional outbox**: the file row and an `outbox_messages` row are saved in one database transaction. A scheduled command publishes outbox rows to the queue, so no job is ever lost. |
| The queue delivers the same message twice | The job locks the row and checks the status. A `completed` file is skipped, and a file another worker is currently processing (holds a *lease*) is skipped. |
| A worker crashes mid-processing | The lease (`processing_until`) expires after 150 seconds and the message is redelivered, so another worker can claim it. |
| S3 is unreachable or a file is missing | The `s3` disk throws errors instead of failing silently, so the job retries and finally marks the file `failed`. |

---

## How it works

```mermaid
sequenceDiagram
    participant UI as React app
    participant API as Laravel API
    participant S3 as Amazon S3
    participant DB as MySQL
    participant Sch as Scheduler (outbox:publish)
    participant Q as Queue (SQS or database)
    participant W as Queue worker (ProcessFileJob)

    UI->>API: POST /api/files (file + Idempotency-Key)
    API->>S3: Put uploads/{uuid}/original
    API->>DB: Transaction: processed_files (pending) + outbox_messages
    API-->>UI: 202 Accepted

    loop every minute
        Sch->>DB: Lock unpublished outbox rows
        Sch->>Q: Dispatch ProcessFileJob(file_uuid)
        Sch->>DB: Mark rows published
    end

    Q->>W: Deliver job
    W->>DB: Lock row, set processing + lease
    W->>S3: Read original, write processed/{uuid}/result.txt
    W->>DB: Set completed

    loop every 5 seconds
        UI->>API: GET /api/files
    end
    UI->>API: GET /api/files/{uuid}/download
    API-->>UI: Temporary signed S3 URL
```

### File status lifecycle

```
pending ──► processing ──► completed
   ▲             │
   │             ▼ (error, retried up to 5 times)
   └──────── pending ──► failed ──(user clicks Retry)──► pending
```

| Setting | Value | Where |
|---|---|---|
| Max upload size | 10 MB | `FileUploadController`, `FileUpload.jsx` |
| Job attempts / backoff / timeout | 5 / 30 s / 120 s | `ProcessFileJob` |
| Processing lease | 150 s | `ProcessFileJob::LEASE_SECONDS` |
| Database queue `retry_after` | 180 s | `config/queue.php` (`DB_QUEUE_RETRY_AFTER`) |
| Outbox publish | every minute, 50 messages per run | `routes/console.php`, `PublishOutboxMessages` |
| Download link lifetime | 10 minutes | `FileUploadController::download` |

---

## Tech stack

- **Backend:** PHP 8.4, Laravel 13, AWS SDK for PHP, Flysystem S3 adapter
- **Frontend:** React 19, Vite, Axios, lucide-react icons
- **Database:** MySQL 8.4 (recommended: the outbox publisher and the job rely on row locks, which SQLite ignores)
- **Storage / queue:** Amazon S3, Amazon SQS (or Laravel's database queue for local development)
- **Local infrastructure:** Docker Compose with PHP-FPM, Nginx, MySQL, Adminer, a queue worker and a scheduler

---

## Project structure

```
.
├── app/
│   ├── Console/Commands/PublishOutboxMessages.php  # outbox:publish – sends outbox rows to the queue
│   ├── Http/Controllers/FileUploadController.php   # upload, list, show, download, retry
│   ├── Http/Resources/ProcessedFileResource.php    # JSON shape of a file
│   ├── Jobs/ProcessFileJob.php                     # the background processing job
│   └── Models/                                     # ProcessedFile, OutboxMessage
├── config/                                         # cors.php, filesystems.php, queue.php, ...
├── database/migrations/                            # processed_files, outbox_messages, jobs, ...
├── docker/
│   ├── nginx/default.conf                          # web server config
│   └── php/                                        # Dockerfile, php.ini, entrypoint.sh
├── docs/images/                                    # README screenshots
├── frontend/                                       # React + Vite app
│   └── src/
│       ├── api/fileApi.js                          # API client
│       └── components/                             # FileUpload, FileList, StatusBadge
├── routes/
│   ├── api.php                                     # /api/files routes
│   └── console.php                                 # scheduler definition
├── tests/Feature/                                  # API and job tests
└── compose.yaml                                    # Docker services
```

---

## Prerequisites

**For Docker setup (recommended):**

- [Git](https://git-scm.com/)
- [Docker Desktop](https://www.docker.com/products/docker-desktop/) (or Docker Engine + Compose v2)
- An AWS account (see [AWS setup](#aws-setup))

**For running without Docker, additionally:**

- [Node.js](https://nodejs.org/) 22 or newer, with npm (for the frontend)

- PHP 8.3+ with extensions `pdo_mysql`, `bcmath`, `intl`, `zip`, `pcntl`
- [Composer](https://getcomposer.org/) 2
- MySQL 8, recommended (you can still run just MySQL in Docker)

---

## AWS setup

The app always stores files in S3. SQS is optional: for local development you can use the database queue instead.

### 1. Create an S3 bucket

1. Open the AWS console → **S3** → **Create bucket**.
2. Pick a name (for example `my-file-processing-bucket`) and a region (for example `ap-south-1`).
3. Keep **Block all public access** turned on. Downloads use temporary signed links, so the bucket does not need to be public.

### 2. (Optional) Create an SQS queue

1. Open **SQS** → **Create queue** → type **Standard**.
2. Name it, for example `file-processing-queue`.
3. Set **Visibility timeout** to **at least 180 seconds**. This must be longer than the job's processing lease (150 s); otherwise a message can be redelivered while it is still being processed.
4. After creating it, copy the queue URL, for example
   `https://sqs.ap-south-1.amazonaws.com/123456789012/file-processing-queue`.
   - `SQS_PREFIX` is everything before the last `/`: `https://sqs.ap-south-1.amazonaws.com/123456789012`
   - `SQS_QUEUE` is the name: `file-processing-queue`

### 3. Create an IAM user with access keys

Create an IAM user (or role) with this policy, replacing the bucket name, region, account ID and queue name:

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {
      "Effect": "Allow",
      "Action": ["s3:PutObject", "s3:GetObject", "s3:DeleteObject"],
      "Resource": "arn:aws:s3:::my-file-processing-bucket/*"
    },
    {
      "Effect": "Allow",
      "Action": ["s3:ListBucket"],
      "Resource": "arn:aws:s3:::my-file-processing-bucket"
    },
    {
      "Effect": "Allow",
      "Action": [
        "sqs:SendMessage",
        "sqs:ReceiveMessage",
        "sqs:DeleteMessage",
        "sqs:ChangeMessageVisibility",
        "sqs:GetQueueAttributes",
        "sqs:GetQueueUrl"
      ],
      "Resource": "arn:aws:sqs:ap-south-1:123456789012:file-processing-queue"
    }
  ]
}
```

Create an **access key** for the user and keep the *Access key ID* and *Secret access key* for the `.env` file. Never commit them.

---

## Quick start with Docker (recommended)

Docker runs everything: the React frontend, the API, the queue worker, the scheduler, MySQL and Adminer. One `docker compose up -d` starts the whole app.

### Services

| Service | What it does | URL / port |
|---|---|---|
| `frontend` | Vite dev server for the React dashboard (live reload). On start it runs `npm install` into its own `node_modules` volume | http://localhost:5173 |
| `nginx` | Web server in front of the API | http://localhost:8000 |
| `app` | PHP-FPM running Laravel. On start it runs `composer install` (if `vendor/` is missing) and `php artisan migrate` | internal |
| `queue` | `php artisan queue:work` – runs `ProcessFileJob` | internal |
| `scheduler` | `php artisan schedule:work` – runs `outbox:publish` every minute | internal |
| `mysql` | MySQL 8.4, data kept in the `mysql-data` volume | `localhost:3306` |
| `adminer` | Database browser | http://localhost:8080 |

`queue` and `scheduler` wait until `app` has finished installing and migrating, so they never start against a half-ready project.

The `frontend` container keeps its own `node_modules` in a Docker volume, separate from any `frontend/node_modules` on your machine, because packages installed on macOS or Windows contain native binaries that do not run in the Linux container. Your source files are shared, so edits on your machine reload the page instantly.

### Step 1 – Clone the repository

```bash
git clone <repository-url> sqs-file-processing
cd sqs-file-processing
```

### Step 2 – Create the backend `.env` file

```bash
cp .env.example .env
```

Open `.env` and fill in your AWS details:

```dotenv
AWS_ACCESS_KEY_ID=your-access-key-id
AWS_SECRET_ACCESS_KEY=your-secret-access-key
AWS_DEFAULT_REGION=ap-south-1
AWS_BUCKET=my-file-processing-bucket
```

Choose a queue:

```dotenv
# Simplest: jobs are stored in the MySQL "jobs" table
QUEUE_CONNECTION=database

# Or use Amazon SQS
QUEUE_CONNECTION=sqs
SQS_PREFIX=https://sqs.ap-south-1.amazonaws.com/123456789012
SQS_QUEUE=file-processing-queue
```

You do **not** need to change any `DB_*` values. Inside Docker the containers are given the MySQL settings directly from `compose.yaml`, which override `.env`.

> **Linux only:** set `DOCKER_UID` and `DOCKER_GID` in `.env` to the output of `id -u` and `id -g`, so files the containers write (logs, cache) belong to your user. macOS and Windows can keep the defaults.

If ports 5173, 8000, 8080 or 3306 are already used on your machine, change `DOCKER_FRONTEND_PORT`, `DOCKER_APP_PORT`, `DOCKER_ADMINER_PORT` or `DOCKER_DB_PORT` in `.env`. The frontend's API URL and the API's allowed CORS origin follow these ports automatically.

### Step 3 – Build the images

```bash
docker compose build
```

### Step 4 – Install dependencies, run migrations and generate the app key

```bash
docker compose run --rm app php artisan key:generate
```

This one command starts MySQL, installs Composer packages into `vendor/`, runs the database migrations and writes `APP_KEY` into your `.env`. The first run can take a few minutes.

### Step 5 – Start everything

```bash
docker compose up -d
```

### Step 6 – Check that it is running

```bash
docker compose ps
```

All seven services should be `Up`, with `mysql` and `app` marked `(healthy)`. Then open:

- **http://localhost:5173 – the dashboard.** On the very first start, `npm install` runs first; follow it with `docker compose logs -f frontend` until Vite prints `ready`.
- http://localhost:8000/up – Laravel health check, should show a green "Application up" page.
- http://localhost:8080 – Adminer. Log in with:

  | Field | Value |
  |---|---|
  | System | MySQL |
  | Server | `mysql` |
  | Username | `laravel` |
  | Password | `secret` |
  | Database | `sqs_file_processing` |

  You should see the `processed_files`, `outbox_messages` and `jobs` tables.

Try an upload as described in [Using the dashboard](#using-the-dashboard).

---

## Running without Docker

Use this if you prefer PHP and Composer installed on your machine.

### Step 1 – Clone and install PHP dependencies

```bash
git clone <repository-url> sqs-file-processing
cd sqs-file-processing
composer install
cp .env.example .env
php artisan key:generate
```

### Step 2 – Start MySQL

Use MySQL 8. The outbox publisher (`FOR UPDATE SKIP LOCKED`) and the job (`lockForUpdate`) rely on row locks to stay safe when several processes run at once. Laravel's SQLite driver silently ignores these locks, so SQLite only works for a quick single-worker try-out. Either use your own MySQL server, or start only the database containers from this project:

```bash
docker compose up -d mysql adminer
```

### Step 3 – Configure `.env`

Fill in the AWS values and queue choice as described in [Step 2 of the Docker guide](#step-2--create-the-backend-env-file), then set the database:

```dotenv
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=sqs_file_processing
DB_USERNAME=laravel
DB_PASSWORD=secret
```

> `DB_PORT` must be **3306** (MySQL), not 8080 (Adminer is a web page, not a database). With the wrong port, `php artisan migrate` hangs.

### Step 4 – Run the migrations

```bash
php artisan migrate
```

### Step 5 – Start the three backend processes

Open **three terminals** in the project folder and keep them running:

```bash
# Terminal 1 – API on http://localhost:8000
php artisan serve --port=8000

# Terminal 2 – queue worker (processes files)
php artisan queue:work --sleep=3

# Terminal 3 – scheduler (publishes the outbox every minute)
php artisan schedule:work
```

All three are required. Without the scheduler, uploads stay `pending` forever. Without the worker, files are queued but never processed.

---

## Running the frontend

The React app lives in [`frontend/`](frontend) and talks to the API at `http://localhost:8000/api`.

**With Docker** it already runs in the `frontend` service at **http://localhost:5173**; there is nothing else to start. Useful commands:

```bash
docker compose logs -f frontend      # Vite output and errors
docker compose restart frontend      # restart the dev server
docker compose exec frontend npm install <package>   # add a package (also update package.json on your machine via git)
```

**Without Docker**, run it on your machine (stop the `frontend` container first if it is running, since both use port 5173):

```bash
cd frontend
cp .env.example .env    # sets VITE_API_BASE_URL=http://localhost:8000/api
npm install
npm run dev
```

Open **http://localhost:5173**.

- The API only accepts browser requests from the origins in `CORS_ALLOWED_ORIGINS` (default `http://localhost:5173` and `http://127.0.0.1:5173`, see [`config/cors.php`](config/cors.php)). Docker sets it from `DOCKER_FRONTEND_PORT`; without Docker, set it in `.env` if you use another address.
- Without Docker, if the API is not on port 8000, update `VITE_API_BASE_URL` in `frontend/.env` and restart `npm run dev`.

### Using the dashboard

1. Drag a file (up to 10 MB) onto the upload card, or click **Click to browse**, then click **Upload file**.
2. The file appears in the **Files** list as `Pending`, and the totals at the top update. Images (JPG, PNG, GIF, WebP, SVG, AVIF, BMP) show a thumbnail; other files show a file icon.
3. Within about a minute the scheduler publishes it, the worker processes it, and the status changes to `Completed`. The dashboard refreshes itself every 5 seconds (or click **Refresh**).
4. Use the search box and the **All / In progress / Completed / Failed** filters to find files.
5. Click the download icon to save the original file to your computer, the retry icon to re-queue a failed file, or the trash icon to delete it from the app and from S3.

### Other frontend commands

```bash
npm run build     # production build into frontend/dist
npm run preview   # serve the production build locally
npm run lint      # oxlint
```

---

## Background processes: queue worker and scheduler

| Process | Command | Why it is needed |
|---|---|---|
| Scheduler | `php artisan schedule:work` | Runs `outbox:publish` every minute, which turns saved outbox rows into queued `ProcessFileJob`s. |
| Queue worker | `php artisan queue:work` | Runs `ProcessFileJob`, which does the actual processing. |

With Docker these are the `scheduler` and `queue` containers. Useful commands:

```bash
# Watch what the worker and scheduler are doing
docker compose logs -f queue scheduler

# Publish the outbox right now instead of waiting for the next minute
docker compose exec app php artisan outbox:publish

# Restart workers after changing PHP code (long-running workers keep old code in memory)
docker compose restart queue scheduler

# See and retry jobs that failed permanently
docker compose exec app php artisan queue:failed
docker compose exec app php artisan queue:retry all
```

Without Docker, run the same `php artisan …` commands directly, and restart `queue:work` after code changes.

### In production

- Run `queue:work` under a process manager such as Supervisor or systemd, and restart it on every deploy (`php artisan queue:restart`).
- Instead of `schedule:work`, add a single cron entry: `* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1`.
- When using SQS, keep the queue's visibility timeout at 180 seconds or more.

---

## Environment variables

Backend (`.env`) – the values specific to this project:

| Variable | Example | Description |
|---|---|---|
| `APP_URL` | `http://localhost:8000` | Base URL of the API. |
| `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | `mysql`, `127.0.0.1`, `3306`, … | Database. Overridden automatically inside Docker. |
| `QUEUE_CONNECTION` | `database` or `sqs` | Where `ProcessFileJob` is queued. |
| `DB_QUEUE_RETRY_AFTER` | `180` | Seconds before the database queue re-delivers an unfinished job. Keep it above 150. |
| `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY` | – | IAM credentials for S3 and SQS. |
| `AWS_DEFAULT_REGION` | `ap-south-1` | Region of the bucket and queue. |
| `AWS_BUCKET` | `my-file-processing-bucket` | S3 bucket for uploads and results. |
| `SQS_PREFIX` | `https://sqs.ap-south-1.amazonaws.com/123456789012` | SQS queue URL without the queue name. |
| `SQS_QUEUE` | `file-processing-queue` | SQS queue name. |
| `DOCKER_FRONTEND_PORT`, `DOCKER_APP_PORT`, `DOCKER_ADMINER_PORT`, `DOCKER_DB_PORT` | `5173`, `8000`, `8080`, `3306` | Host ports used by Docker. |
| `CORS_ALLOWED_ORIGINS` | `http://localhost:5173,http://127.0.0.1:5173` | Comma-separated browser origins allowed to call the API. Set automatically inside Docker. |
| `DOCKER_DB_DATABASE`, `DOCKER_DB_USERNAME`, `DOCKER_DB_PASSWORD`, `DOCKER_DB_ROOT_PASSWORD` | `sqs_file_processing`, `laravel`, `secret`, `root` | MySQL credentials created by Docker. Change them before the first `docker compose up`; they are only applied when the MySQL volume is created. |
| `DOCKER_UID`, `DOCKER_GID` | `1000` | Linux only: your user and group IDs. |

Frontend (`frontend/.env`):

| Variable | Example | Description |
|---|---|---|
| `VITE_API_BASE_URL` | `http://localhost:8000/api` | Base URL of the Laravel API. Set automatically inside Docker; only needed in `frontend/.env` without Docker. |

---

## API reference

Base URL: `http://localhost:8000/api`. Always send `Accept: application/json`.

| Method | Path | Description |
|---|---|---|
| `POST` | `/files` | Upload a file. |
| `GET` | `/files` | List files, newest first, 20 per page (`?page=2`). |
| `GET` | `/files/{uuid}` | Get one file. |
| `GET` | `/files/{uuid}/download` | Get a temporary link that downloads the original file. |
| `GET` | `/files/{uuid}/thumbnail` | Redirects to a temporary link that shows an image upload inline. Used by the list's thumbnails; `404` for non-image files. |
| `POST` | `/files/{uuid}/retry` | Re-queue a failed file. |
| `DELETE` | `/files/{uuid}` | Delete a file from S3 (original and processed output) and the database. |

### Upload a file

`Idempotency-Key` is **required** and must be a UUID. Send the same key again to safely retry the same upload.

```bash
curl -X POST http://localhost:8000/api/files \
  -H "Accept: application/json" \
  -H "Idempotency-Key: $(uuidgen)" \
  -F "file=@/path/to/document.pdf"
```

| Status | Meaning |
|---|---|
| `202` | Uploaded and queued for processing. |
| `200` | This key was already used for the same file; the existing record is returned. |
| `409` | This key was already used for a *different* file. |
| `422` | Missing or invalid file (over 10 MB), or missing / non-UUID `Idempotency-Key`. |

Response (`202`):

```json
{
  "message": "File uploaded successfully.",
  "data": {
    "file_uuid": "9b1d0c1e-5a8f-4c3e-9a51-2f3b6f0d8c41",
    "original_name": "document.pdf",
    "status": "pending",
    "attempts": 0,
    "error_message": null,
    "processed_at": null,
    "created_at": "2026-12-24T10:00:00+00:00"
  }
}
```

### List files

```bash
curl -H "Accept: application/json" http://localhost:8000/api/files
```

Returns `{ "data": [ …files… ], "links": { … }, "meta": { "current_page": 1, "last_page": 1, "total": 3, … } }`.

### Download a processed file

```bash
curl -H "Accept: application/json" http://localhost:8000/api/files/{uuid}/download
```

- `200` → `{ "download_url": "https://…signed S3 link…" }`, valid for 10 minutes.
- `409` → the file is not `completed` yet.
- `404` → the file or its processed output does not exist.

### Retry a failed file

```bash
curl -X POST -H "Accept: application/json" http://localhost:8000/api/files/{uuid}/retry
```

- `202` → queued again; status is back to `pending`.
- `409` → only files with status `failed` can be retried.

### Delete a file

```bash
curl -X DELETE -H "Accept: application/json" http://localhost:8000/api/files/{uuid}
```

Deletes `uploads/{uuid}/original` and `processed/{uuid}/result.txt` from S3, then the database record and its outbox messages.

- `200` → deleted.
- `409` → a worker is processing the file right now; try again once it finishes.
- `404` → no such file.
- `500` → S3 refused the delete (for example, missing `s3:DeleteObject` permission). Nothing is removed from the database, so you can retry.

---

## Running tests

The tests use an in-memory SQLite database and a fake S3 disk, so they need **no AWS account and no MySQL**.

```bash
# With Docker
docker compose exec app php artisan test

# Without Docker
php artisan test
```

Format PHP code before committing:

```bash
vendor/bin/pint
```

---

## Everyday commands

| Task | Command |
|---|---|
| Start everything | `docker compose up -d` |
| Stop everything | `docker compose down` |
| Stop and **delete the database** | `docker compose down -v` |
| Rebuild after changing anything in `docker/php/` or after `git pull` | `docker compose up -d --build` |
| Run an Artisan command | `docker compose exec app php artisan <command>` |
| Run migrations | `docker compose exec app php artisan migrate` |
| Open a shell in the app container | `docker compose exec app bash` |
| Follow all logs | `docker compose logs -f` |
| Laravel log file | `storage/logs/laravel.log` |
| List API routes | `docker compose exec app php artisan route:list --path=api` |

> The `app` container runs `php artisan migrate --force` every time it starts. To turn that off, remove `RUN_MIGRATIONS: "true"` from the `app` service in `compose.yaml`.

---

## Troubleshooting

**`php artisan migrate` hangs on your machine**
`DB_PORT` in `.env` is probably `8080`, which is Adminer, a web page. MySQL is on `3306`.

**Files stay `Pending` forever**
The scheduler is not running. Check `docker compose ps` for the `scheduler` service, or run `php artisan schedule:work`. You can publish immediately with `php artisan outbox:publish`.
If `queue` and `scheduler` are stuck in `Created` and `app` stays `health: starting`, the Docker image is out of date (the startup script is baked into it). Run `docker compose up -d --build`.

**Files go `Pending` → `Processing` and then `Failed`**
Read the error shown in the list or in `storage/logs/laravel.log`. The usual causes are wrong AWS credentials, a wrong bucket or region, or missing IAM permissions.

**Upload returns `500`**
Usually S3 rejected the upload (wrong credentials, bucket name or region). Check `storage/logs/laravel.log`.

**Upload returns `422 Valid Idempotency-Key required`**
When calling the API from Postman or curl, add an `Idempotency-Key` header containing a UUID.

**The frontend says "Unable to load files" or the browser console shows a CORS error**
Check that the API is up (http://localhost:8000/up) and that you opened the dashboard on an origin listed in `CORS_ALLOWED_ORIGINS` (by default `http://localhost:5173`). With Docker, see `docker compose logs frontend app`.

**`The route api/files could not be found` when opening the URL in a browser**
A browser address bar sends `GET`. `GET /api/files` lists files; uploading requires `POST`. If even `GET` returns this, run `php artisan route:clear`.

**Code changes are not picked up by the worker**
Workers keep code in memory. Run `docker compose restart queue scheduler`, or restart `php artisan queue:work`.

**Port already in use when starting Docker**
Change `DOCKER_FRONTEND_PORT`, `DOCKER_APP_PORT`, `DOCKER_ADMINER_PORT` or `DOCKER_DB_PORT` in `.env`, then run `docker compose up -d` again. If 5173 is taken by an `npm run dev` you started yourself, stop that instead.
