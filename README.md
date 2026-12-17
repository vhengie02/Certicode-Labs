# CertiCode Labs

> **Next-Generation AI-Proctored Programming Laboratory & Assessment Platform**  
> Integrated seamlessly with the **CertiCode Labs VS Code Extension**, **Laravel 12 Backend**, **Pusher Channels live updates**, and **Instructor Live Monitoring Dashboard**.

---

## Table of Contents
- [Overview](#overview)
- [Core Features & Architecture](#core-features--architecture)
  - [1. Lab Availability Modes: Live Lab vs. Open Lab](#1-lab-availability-modes-live-lab-vs-open-lab)
  - [2. Real-Time Line Diff Tracking](#2-real-time-line-diff-tracking)
  - [3. Collaborative Team Chat & Ephemeral Storage](#3-collaborative-team-chat--ephemeral-storage)
  - [4. AI Proctoring & Anomaly Telemetry](#4-ai-proctoring--anomaly-telemetry)
  - [5. Camera Presence Gate & Continuous Verification](#5-camera-presence-gate--continuous-verification)
  - [6. In-Lab VS Code Sidebar & Live Leaderboard](#6-in-lab-vs-code-sidebar--live-leaderboard)
  - [7. Instructor Live Monitoring Panel](#7-instructor-live-monitoring-panel)
  - [8. Session Closure, Course Competency & E-Certification](#8-session-closure-course-competency--e-certification)
- [System Architecture](#system-architecture)
- [Getting Started](#getting-started)
  - [Prerequisites](#prerequisites)
  - [Installation](#installation)
  - [Environment Configuration](#environment-configuration)
  - [Running the Local Development Stack](#running-the-local-development-stack)
- [VS Code Extension](#vs-code-extension)
  - [Installing Pre-built VSIX](#installing-pre-built-vsix)
  - [Building from Source](#building-from-source)
- [Automated Testing](#automated-testing)
- [Production & Cloud Deployment](#production--cloud-deployment)
  - [Vercel Serverless & Cron Execution](#vercel-serverless--cron-execution)
- [License](#license)

---

## Overview

**CertiCode Labs** is an intelligent coding lab and proctoring platform designed to evaluate programming competencies in realistic IDE environments. Rather than confining students to basic web code editors, CertiCode Labs connects directly to **Microsoft VS Code** via a dedicated companion extension while streaming real-time telemetry, line-level contributions, and live leaderboards back to the instructor dashboard.

---

## Core Features & Architecture

### 1. Lab Availability Modes: Live Lab vs. Open Lab
Instructors configure lab accessibility independently of participation mode (Solo or Team):
* **Live Lab**:
  * Inaccessible to students until the instructor manually opens it (`openLive`).
  * Runs on a **shared synchronous countdown timer** for all students simultaneously.
  * Late joiners receive only the remaining window time.
  * When the timer expires, all active sessions are auto-submitted and closed; late joiners are strictly blocked (`live_expired`).
  * If reopened, countdown resumes with leftover time only, unless explicitly extended with additional minutes.
* **Open Lab**:
  * Self-paced; available immediately upon creation throughout active course duration.
  * Individual per-student timer begins when the student initiates the lab.
  * An attempt ends when it is submitted, when the instructor ends it, or when the course concludes. It stops accepting work once the per-student time limit and a short grace period run out.
  * An optional due date shows students how long is left, then how late they are. Late work is still accepted.
* **Phones and tablets**: Students can read any lab on a phone or tablet but can only start one from a computer, since labs run in VS Code. Both the lab page and the start route enforce this (`DeviceLabel::isHandheld`).

### 2. Real-Time Line Diff Tracking
* Calculates line-level deltas (`+added`, `-deleted`, `~modified`) against the original starter file baseline in real time.
* **Solo Mode**: Tracks personal diff stats and displays compact diff counters in the VS Code sidebar.
* **Team Mode**: Shows each teammate's share of the team's changed lines, with avatar colors and contribution percentages. It counts lines per teammate; it doesn't attribute individual lines.
* **Transport**: The extension sends diffs over REST. When Pusher is set up, the server broadcasts them (`DiffUpdated`) to the sidebar and the monitoring panel. Without it, both poll.

### 3. Team Leader & Team Submit
* Each team on a group lab has a leader, the only member who can submit. The AI grades that one submission, and every teammate who opened the lab gets the same score, tasks and feedback. A teammate who never opened it gets no grade and shows as "Did not take part" on the monitoring page.
* **Who leads**: the student who starts the team, the teammate the instructor picks on the Teams page, or else the first teammate to open the lab. The leader can hand over. Teammates can vote: someone leads once more than half of the other teammates choose them. The instructor can change the leader at any time.
* **One clock**: on timed labs the team's time starts when its first teammate opens the lab.
* **Typing together**: teammates edit the same files at the same time, each in their own VS Code. Each code file is a Yjs document; edits travel over a Supabase Realtime Broadcast channel, sealed with AES-256-GCM using a per-attempt key the server gives only to the team's members (`GET /api/v1/sessions/{id}/team-doc`). The server keeps the sealed edits (`team_doc_updates`) for late joiners and never reads them. A teammate's edit is never counted as the student's typing or paste, and line counts credit each line to whoever wrote it.
* Off unless `TEAM_SYNC_SUPABASE_URL` and `TEAM_SYNC_SUPABASE_KEY` (the publishable key, never a secret one) are set; then teammates work in their own copies. Each send costs Realtime quota once for the sender and once per teammate; `TEAM_SYNC_MIN_SEND_INTERVAL_MS` (default 400) sets the pace. Design: `docs/superpowers/specs/2026-11-12-group-lab-coediting-design.md`.

### 4. Collaborative Team Chat & Ephemeral Storage
* Embedded in the VS Code sidebar and web platform exclusively during team exercises.
* Also carries notices from the app: a teammate joined or left, someone voted, the leader changed.
* Partitioned strictly by `group_id` and `lab_session_id`.
* **Ephemeral Lifecycle**: Auto-cleared and purged from the database immediately upon session completion.

### 5. AI Proctoring & Anomaly Telemetry
* **WPM Behavioral Baseline**: Tracks continuous typing speed over rolling time windows.
* **Smart Paste Anomaly Detection**:
  * **Suppression Rule A**: Ignores paste if content matches the lab's starter files, or is the student's own code: already in the same file, in an open lab file, or cut from one of them earlier in the attempt.
  * **Suppression Rule B**: Ignores paste if content matches a teammate's recent message in the active team chat. The student's own messages don't count, so pasting outside code into chat first doesn't excuse it.
  * **Paste and Drop Check**: Flags a remaining paste to the instructor panel only if the inserted text was really pasted or dropped: the editor announced the paste or drop (text dragged in from a browser never touches the clipboard), or the text is on the clipboard. A paste at several cursors at once is checked as one paste. These rules are deterministic; no AI reviews a paste.
  * **Added File Check**: Flags a code file of 5 or more lines that appears in the lab folder without being written in the editor, such as one copied in from the file explorer, downloaded, or written by another program. Added files are sent with the lab, so a whole pasted file would otherwise go unflagged. Files a teammate shares and copies of the student's own lab files are not flagged.
  * **Large Insert Check**: Flags 100 or more characters of code that arrive without being typed or pasted, such as from an AI tool. Blocks that arrive within a few seconds count as one insert. Generated code and large snippets can also raise it, so the flag is medium severity.
* **Focus-Lost Tracking**: Hooks OS-level VS Code window focus (`onDidChangeWindowState`), ignoring sidebar tab switches and the extension's own modal dialogs (native windows on Windows).
* **Three Warnings, Then the Lab's Anomaly Mode**: A counted flag gives the student a warning, at most one every two minutes. The third runs the mode set on the lab: **Alert me** (the instructor stops or pauses the attempt, or deducts points), **Pause and wait for me** (the attempt is paused at once), or **Stop and submit**. A paused attempt takes no grading and its time stands still in an open lab; VS Code makes the lab's code files read-only meanwhile. The instructor resumes it, with the warnings started over, or stops it.

### 6. Camera Presence Gate & Continuous Verification
* **Pre-Lab Gate**: Requires browser webcam permission and passes on-device face detection (face-api) before the lab workspace is unlocked. A dim room gets a stronger check on a brightened frame, but a face must still be detected. A pass in a dim room is recorded for the instructor. Three failed checks in a row lock the lab for 15 minutes and alert the instructor. Every way of starting a lab needs a recent pass. Detection runs in the browser, and the server refuses pictures the lab page can't have taken. With `FACE_COUNT_ENABLED` on, the `api/face-count.js` function counts the faces in the passing picture again on the server, and a different count flags the attempt for the instructor. Without face scans, nothing can tell a real photo of the student held up to the camera from the student, so the check deters and doesn't prove presence.
* **Face Enrollment & Matching**: With `FACE_SCAN_ENABLED` on, every student scans their face once after signing in (turn the head both ways, face the front, blink), with a separate face data consent. The `api/face-analyze.js` function measures the pictures and Laravel checks the turns, the blink and that one person is in every picture, then keeps an encrypted 128-number face fingerprint, never a picture. Each pre-lab check is a short scan matched with it (over 0.6 fails, 0.5 to 0.6 passes with a flag), and the lab page compares the face every 2 minutes during a lab. A mismatch the server confirms during a lab gives the student an anomaly warning; one the server couldn't check is flagged for the instructor only. Students can delete or redo it in Settings; it is deleted after 12 months without a sign-in.
* **Continuous Background Proctoring**: Performs non-interruptive periodic background presence checks. Mid-session face-loss alerts are quietly streamed to the instructor with snapshot attachments while the student continues working.

### 7. In-Lab VS Code Sidebar & Live Leaderboard
* Live session timer countdown synced with backend.
* Task checklists with completion statuses and instant AI compiler/runtime feedback.
* **Task Failure Rule**: If code contains compiler/runtime errors, the task is marked failed automatically.
* **Live Leaderboard**: Displays rank ordered by tasks completed (descending) with completion time as the tiebreaker.

### 8. Instructor Live Monitoring Panel
* Roster view sortable alphabetically by student last name or team group name.
* Live metric stream displaying real-time WPM, completed task counters, and team contribution percentages.
* Comprehensive chronological anomaly timeline with captured camera snapshot previews.
* Monitoring, Gradebook and Reports are in the instructor's side menu, and each page has a Class dropdown to switch between classes.

### 9. Session Closure, Course Competency & E-Certification
* **Lab Closure**: Closes open attempts with their last graded score, updates competency scores, and purges chat. Closing doesn't call the AI grader.
* **Course Completion**: Counts the labs where a student reached the class's lab pass score, and compares that share of all labs with an instructor-configured passing threshold (e.g. 75%). Grades awaiting instructor review do not count. Competency scores are tracked separately and do not affect certificates.
* **E-Certification**: Issues certificates with QR codes to qualifying students when the class ends, or earlier when a student claims one. Each has a random verification code that a public page looks up in the database; certificates are not cryptographically signed.

---

## System Architecture

```mermaid
flowchart TD
    subgraph Client ["VS Code Extension (Student Work Surface)"]
        Sidebar["In-Lab Sidebar<br/>(Tasks, Timer, Leaderboard, Diff)"]
        Watcher["Continuous FileSystemWatcher<br/>(Starter File Integrity)"]
        DiffEngine["Diff Engine<br/>(Line-Level Changes)"]
        FocusSensor["Focus Sensor<br/>(OS Window Focus State)"]
        PasteSensor["Paste Sensor<br/>(WPM Baseline & Anomaly Rules)"]
    end

    subgraph Transport ["Transport Layer"]
        WS["Live Updates<br/>(Pusher Channels, optional)"]
        REST["REST API<br/>(X-Session-Token or session cookie)"]
    end

    subgraph Backend ["Laravel Backend & Services"]
        Controllers["Session, Telemetry & Lab Controllers"]
        AIService["AI Grader (Claude)"]
        DB[(SQL Database)]
        Scheduler["Artisan Scheduler & Cron"]
    end

    subgraph Instructor ["Instructor Web Platform"]
        Monitor["Live Monitoring Panel<br/>(Telemetry, WPM, Anomaly Stream & Images)"]
        CourseSettings["Course Management<br/>(Threshold %, End Date, Certificates)"]
    end

    Sidebar <--> REST
    DiffEngine --> REST
    FocusSensor --> REST
    PasteSensor --> REST
    Watcher --> Sidebar
    
    REST <--> Controllers
    Controllers --> WS
    WS --> Sidebar
    WS --> Monitor
    Controllers <--> DB
    Controllers <--> AIService
    Scheduler --> Controllers
    Controllers --> CourseSettings
```

---

## Getting Started

### Prerequisites
* **PHP 8.2+** (with `bcmath`, `curl`, `mbstring`, `pdo_sqlite` or `pdo_mysql`, `fileinfo`)
* **Composer 2+**
* **Node.js 18+** & **npm 9+**
* **Microsoft VS Code** (version 1.75.0 or later)

### Installation

1. **Clone the repository**:
   ```bash
   git clone https://github.com/vhengie02/Certicode-Labs.git
   cd "Certicode Labs"
   ```

2. **Install PHP dependencies**:
   ```bash
   composer install
   ```

3. **Install JavaScript dependencies**:
   ```bash
   npm install
   ```

4. **Prepare Environment File**:
   ```bash
   cp .env.example .env
   php artisan key:generate
   ```

5. **Run Database Migrations & Symlink Storage**:
   ```bash
   php artisan migrate
   php artisan storage:link
   ```

---

### Environment Configuration

Key variables in `.env`:

```ini
# Application URL
APP_URL=http://localhost:8000

# Database
DB_CONNECTION=sqlite

# Live updates. Leave as null to poll instead; set to pusher with the keys below to enable them.
BROADCAST_CONNECTION=null
# PUSHER_APP_ID=
# PUSHER_APP_KEY=
# PUSHER_APP_SECRET=
# PUSHER_APP_CLUSTER=mt1

# AI Evaluation Engine
ANTHROPIC_API_KEY=your-anthropic-api-key

# Cron Security Token (Used by Vercel Cron / Cloud Scheduler)
CRON_SECRET=your-secure-cron-token
```

---

### Running the Local Development Stack

Run each component in a separate terminal window:

```bash
# 1. Laravel Web Application
php artisan serve

# 2. Frontend Asset Bundler
npm run dev

# 3. Background Scheduled Tasks (auto-close expired live labs & conclude classes)
php artisan schedule:work
```

---

## VS Code Extension

The companion extension enables students to code in their native VS Code editor with starter files, live task checklists, diff pill counters, and proctoring telemetry.

### Installing Pre-built VSIX
The pre-compiled extension package (**v1.11.9**) is maintained in `public/downloads/certicode-labs.vsix`:

```bash
code --install-extension public/downloads/certicode-labs.vsix --force
```

### Building from Source
To compile and package the extension manually:

```bash
cd certicode-labs-extension
npm install
npx tsc -p ./
npx @vscode/vsce package -o ../public/downloads/certicode-labs.vsix
```

### Releasing a New Version
The file keeps the stable name `certicode-labs.vsix`, so old builds and bookmarks still find it, but students save it as `certicode-labs-<version>.vsix`. When you bump the version, change it in all of these, then rebuild the `.vsix`:

- `certicode-labs-extension/package.json` and `package-lock.json` (`npm version <x.y.z> --no-git-tag-version`)
- `latest_version` in `config/services.php`
- the `filename` in the `Content-Disposition` header for `/downloads/certicode-labs.vsix` in `vercel.json`
- `min_version` in `config/services.php` too, if every student should be told to update

`ExtensionDownloadNameTest` fails if any of these, or the built `.vsix`, disagree.

---

## Automated Testing

CertiCode Labs includes a test suite covering:
* Live Lab availability lifecycle, synchronous countdowns, and late-joiner gating
* Pre-lab camera face detection gates and continuous proctoring
* OS focus loss and typing anomaly telemetry
* Real-time WebSocket broadcasting events
* Course conclusion and certificate issuance
* Multi-file starter code synchronization and REST fallback

Run the test suite:
```bash
php artisan test
```

---

## Production & Cloud Deployment

### Vercel Serverless & Cron Execution
The repository includes a production-ready `vercel.json` configuration:
* **Serverless PHP Runtime**: Routes web requests through `api/index.php`.
* **Server face count** (`api/face-count.js`, Node, off by default): counts the faces in a passing pre-lab camera picture with the same face-api models and passes as the lab page (TensorFlow.js on WebAssembly, about 21 MB bundled). The PHP runtime has no GD or Imagick, so it runs beside Laravel. To turn it on, set the same random `FACE_COUNT_SECRET` for the whole project, `FACE_COUNT_URL=https://<production domain>/api/face-count`, then `FACE_COUNT_ENABLED=true`, and redeploy. `FACE_COUNT_TIMEOUT` (seconds, default 10) bounds the wait; a check the function can't answer in time passes as before and is recorded as unverified. Node tests: `npm test`.
* **Face scan** (`api/face-analyze.js`, Node, off by default): measures face scan pictures (face count, head turn, eye openness, face fingerprint) with the landmark and recognition models in `public/models`. To turn it on, run the `face_enrollments` migration, set `FACE_ANALYZE_URL=https://<production domain>/api/face-analyze` and either `FACE_ANALYZE_SECRET` or the face count's `FACE_COUNT_SECRET` (the function reads the same variable), deploy, then set `FACE_SCAN_ENABLED=true` and redeploy. `FACE_ANALYZE_TIMEOUT` (seconds, default 25) bounds the wait. With it on, every student is sent to the scan at their next sign-in.
* **Static Assets**: Automatically maps `/build/*` and `/downloads/*` (direct `.vsix` distribution).
* **Automated Vercel Crons**: Configured to call `/api/cron/tick` once a day, at 16:00 UTC:
  ```json
  "crons": [
    {
      "path": "/api/cron/tick",
      "schedule": "0 16 * * *"
    }
  ]
  ```
  The `/api/cron/tick` endpoint executes:
  1. `certicode:close-expired-live-labs`
  2. `certicode:auto-conclude-expired-classes`
  3. `model:prune` for old anomalies and telemetry
  4. `certicode:expire-old-snapshots`

  A live lab doesn't wait for this tick. An expired lab stops accepting work after a 60-second grace period, and it closes the next time a student or the monitoring panel loads it. A class past its end date concludes the first time anyone opens its page, or on the daily tick if nobody does. The schedule stays daily because the Vercel Hobby plan doesn't allow more frequent crons.

---

## License

This project is licensed under the MIT License.
