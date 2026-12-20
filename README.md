# English Vocab Pro

A lightweight, self-hosted spaced repetition (SRS) vocabulary trainer built with **PHP**, **SQLite / MySQL**, and **Vanilla JavaScript**.

No copyrighted book content is bundled in this repository. Each user can import their own private vocabulary books (`.json` or `.csv`) directly from the web interface—imported books, units, words, and study tips are **private to the account that uploaded them**.

## Features

- **Adaptive Spaced Repetition (SM-2 + 5-Box Leitner):** Schedules difficult words for the next day and graduates mastered words to longer intervals.
- **Per-User Private Book Library:** Every signed-in user can upload `.json` or `.csv` book files that are visible only to their own account, and remove them anytime.
- **Personal Custom Vocabulary Deck:** Add, edit, and delete individual custom words directly inside the app.
- **3 Interactive Study Modes:** 3D Flashcards, Multiple-Choice Definition Quiz, and Spelling Lab.
- **Word Bank & Study Tips:** Filter by book, unit, mastery level, bookmarks, trouble words, and exam tips.
- **Study History & Analytics:** Daily goal ring, XP, streaks, 7-day activity chart, and full review log.
- **Browser Pronunciation Support:** Built-in Web Speech / downloadable voice settings.
- **Zero-Config Database:** Defaults to SQLite (auto-created on first request) with optional MySQL support in `config.php`.

## Quick Start

### Option 1: PHP Built-in Server (Local)

```bash
php -S localhost:8000
```

Open `http://localhost:8000` in your browser, create an account (or click **Instant 1-Click Demo Account**), and import a book from **Books → Import Book**.

### Option 2: Apache / Nginx Hosting

Upload the project folder to a PHP 8+ web host with `pdo_sqlite` (or `pdo_mysql` if you switch `DB_DRIVER` to `'mysql'` in `config.php`). Make sure the `data/` directory is writable by PHP.

`data/.htaccess` and `local_books/.htaccess` block direct browser access to database files and local private books on Apache.

## Importing Vocabulary Books

Click **Import Book** from the Dashboard or Books view and upload a `.json` or `.csv` file (up to 10 MB). All imported content is automatically scoped to your logged-in user account.

Template files are included in [`examples/`](examples/):

- [`examples/sample-book.json`](examples/sample-book.json)
- [`examples/sample-book.csv`](examples/sample-book.csv)

### Supported JSON Formats

1. **Book Pack Format** (`books`, `units`, `words`, optional `tips`) — automatically reads book metadata, units, words, and study tips.
2. **Single-Book Format** (`book`, optional `units`, `words`, optional `tips`).
3. **Word Array Format** (`[{ "word": "...", "en_definition": "...", ... }]`) — uses the optional form fields (or filename) as book details.

### Supported CSV Columns

| Column | Required | Notes |
| --- | --- | --- |
| `word` | Yes | English word or phrase |
| `en_definition` (or `definition`) | No | English definition |
| `part_of_speech` (or `pos`) | No | e.g. `noun`, `verb`, `adjective` |
| `fa_meaning` | No | Optional Persian short meaning |
| `fa_definition` | No | Optional Persian explanation |
| `examples` | No | Separate multiple examples with `\|` |
| `collocations` | No | Separate multiple collocations with `\|` |
| `unit_number` (or `unit`) | No | Defaults to `1` |
| `unit_title` | No | Optional title for the unit |
| `skill` | No | e.g. `Reading`, `Writing`, `Listening` |

## Configuration

Edit `config.php` to switch between SQLite (default) and MySQL, or change the timezone.

## Copyright & Privacy Notice

- This repository ships **only** the application code and a small original sample template (`examples/`).
- Do not commit copyrighted vocabulary books or personal SQLite databases. The `.gitignore` already excludes `local_books/`, `data/*.sqlite*`, and `*.zip`.
- Each user's imported books are isolated via `owner_user_id` and are not shared across accounts.

## License

Released under the [MIT License](LICENSE).
