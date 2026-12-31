<?php

declare(strict_types=1);

namespace Webgentic\Local\Storage;

/**
 * Forward-only numbered migrations.
 *
 * There are no down migrations. An install is one site with one database file, so undoing a
 * schema change means restoring a backup of that file.
 *
 * Add a migration by appending to all(). Never edit one that has shipped.
 */
final class Migrations
{
    /** @return array<int, array{name: string, sql: list<string>}> */
    public static function all(): array
    {
        return [
            1 => [
                'name' => 'initial',
                'sql' => [
                    // One row, id = 1: what this install is, so the daemon does not have to
                    // work it out again and the interface can show it.
                    'CREATE TABLE install (
                        id              INTEGER PRIMARY KEY CHECK (id = 1),
                        claimed_at      INTEGER NULL,
                        cms             TEXT    NOT NULL DEFAULT \'\',
                        doc_root        TEXT    NOT NULL DEFAULT \'\',
                        app_root        TEXT    NOT NULL DEFAULT \'\',
                        created_at      INTEGER NOT NULL
                    )',

                    // The one-time claim code, stored as a hash. It is deleted in the same
                    // transaction that creates the owner, so a claimed install has no row.
                    'CREATE TABLE claim (
                        id              INTEGER PRIMARY KEY CHECK (id = 1),
                        code_hash       TEXT    NOT NULL,
                        attempts        INTEGER NOT NULL DEFAULT 0,
                        locked_until    INTEGER NULL,
                        created_at      INTEGER NOT NULL
                    )',

                    // password_hash is NULL for a user who signs in through the CMS: there is
                    // no local password to store.
                    'CREATE TABLE users (
                        id              INTEGER PRIMARY KEY AUTOINCREMENT,
                        email           TEXT    NOT NULL UNIQUE,
                        display_name    TEXT    NOT NULL DEFAULT \'\',
                        password_hash   TEXT    NULL,
                        source          TEXT    NOT NULL CHECK (source IN (\'local\', \'cms\')),
                        cms_user_id     TEXT    NULL,
                        is_owner        INTEGER NOT NULL DEFAULT 0,
                        created_at      INTEGER NOT NULL,
                        last_login_at   INTEGER NULL
                    )',

                    // Only the SHA-256 of the cookie value is stored, so a copy of this table
                    // does not contain usable session cookies.
                    'CREATE TABLE sessions (
                        id              INTEGER PRIMARY KEY AUTOINCREMENT,
                        token_hash      TEXT    NOT NULL UNIQUE,
                        user_id         INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                        csrf_token      TEXT    NOT NULL,
                        created_at      INTEGER NOT NULL,
                        last_seen_at    INTEGER NOT NULL,
                        expires_at      INTEGER NOT NULL,
                        user_agent_hash TEXT    NOT NULL DEFAULT \'\'
                    )',
                    'CREATE INDEX sessions_expires ON sessions(expires_at)',

                    // Failed sign-ins are recorded by email and by IP address (the `kind`
                    // column), so lockouts apply per account and per address.
                    'CREATE TABLE login_attempts (
                        id              INTEGER PRIMARY KEY AUTOINCREMENT,
                        identifier      TEXT    NOT NULL,
                        kind            TEXT    NOT NULL CHECK (kind IN (\'email\', \'ip\')),
                        failed_at       INTEGER NOT NULL
                    )',
                    'CREATE INDEX login_attempts_lookup ON login_attempts(kind, identifier, failed_at)',

                    // State values for the CMS sign-in handshake. Each is created here and
                    // can be used once.
                    'CREATE TABLE cms_states (
                        state           TEXT    PRIMARY KEY,
                        created_at      INTEGER NOT NULL,
                        consumed_at     INTEGER NULL
                    )',

                    'CREATE TABLE conversations (
                        id              INTEGER PRIMARY KEY AUTOINCREMENT,
                        user_id         INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                        title           TEXT    NOT NULL DEFAULT \'\',
                        claude_session  TEXT    NULL,
                        created_at      INTEGER NOT NULL,
                        updated_at      INTEGER NOT NULL
                    )',

                    // stream_path names a file. The transcript is kept in an append-only JSONL
                    // file, not in this table (see Agent\StreamLog).
                    'CREATE TABLE turns (
                        id              INTEGER PRIMARY KEY AUTOINCREMENT,
                        conversation_id INTEGER NOT NULL REFERENCES conversations(id) ON DELETE CASCADE,
                        phase           TEXT    NOT NULL CHECK (phase IN (\'plan\', \'edit\')),
                        prompt          TEXT    NOT NULL,
                        status          TEXT    NOT NULL CHECK (status IN
                                            (\'queued\', \'running\', \'complete\', \'failed\',
                                             \'interrupted\', \'limit_reached\')),
                        stream_path     TEXT    NOT NULL DEFAULT \'\',
                        stream_bytes    INTEGER NOT NULL DEFAULT 0,
                        exit_code       INTEGER NULL,
                        failure_reason  TEXT    NULL,
                        child_pid       INTEGER NULL,
                        started_at      INTEGER NOT NULL,
                        ended_at        INTEGER NULL
                    )',

                    // One proposed change. parent_commit is the commit a revert restores to.
                    // It is recorded when the change is applied, so later commits cannot move it.
                    'CREATE TABLE changes (
                        id              INTEGER PRIMARY KEY AUTOINCREMENT,
                        conversation_id INTEGER NOT NULL REFERENCES conversations(id) ON DELETE CASCADE,
                        turn_id         INTEGER NULL REFERENCES turns(id) ON DELETE SET NULL,
                        summary         TEXT    NOT NULL DEFAULT \'\',
                        plan            TEXT    NOT NULL DEFAULT \'\',
                        stage_dir       TEXT    NOT NULL DEFAULT \'\',
                        status          TEXT    NOT NULL CHECK (status IN
                                            (\'proposed\', \'refused\', \'rejected\', \'applied\',
                                             \'reverted\', \'revert_conflict\')),
                        refused_reason  TEXT    NULL,
                        parent_commit   TEXT    NULL,
                        commit_hash     TEXT    NULL,
                        reverted_by     INTEGER NULL REFERENCES changes(id) ON DELETE SET NULL,
                        created_at      INTEGER NOT NULL,
                        decided_at      INTEGER NULL,
                        decided_by      INTEGER NULL REFERENCES users(id) ON DELETE SET NULL
                    )',

                    'CREATE TABLE change_files (
                        id              INTEGER PRIMARY KEY AUTOINCREMENT,
                        change_id       INTEGER NOT NULL REFERENCES changes(id) ON DELETE CASCADE,
                        path            TEXT    NOT NULL,
                        operation       TEXT    NOT NULL CHECK (operation IN (\'add\', \'modify\', \'delete\')),
                        before_sha      TEXT    NULL,
                        after_sha       TEXT    NULL,
                        lines_added     INTEGER NOT NULL DEFAULT 0,
                        lines_removed   INTEGER NOT NULL DEFAULT 0
                    )',
                    'CREATE INDEX change_files_change ON change_files(change_id)',

                    // Append-only: the code only inserts rows here.
                    'CREATE TABLE audit (
                        id              INTEGER PRIMARY KEY AUTOINCREMENT,
                        at              INTEGER NOT NULL,
                        actor           TEXT    NOT NULL,
                        action          TEXT    NOT NULL,
                        subject         TEXT    NOT NULL DEFAULT \'\',
                        detail          TEXT    NOT NULL DEFAULT \'\',
                        ip              TEXT    NOT NULL DEFAULT \'\'
                    )',
                    'CREATE INDEX audit_at ON audit(at)',
                ],
            ],
            2 => [
                'name' => 'reviewed-diff-fingerprint',
                'sql' => [
                    // A hash of the diff the reviewer saw. Approval is refused if the staging
                    // copy no longer matches it.
                    'ALTER TABLE changes ADD COLUMN diff_fingerprint TEXT NULL',
                ],
            ],
            3 => [
                'name' => 'attachments',
                'sql' => [
                    // A file attached to a conversation. stored_name is the name on disk,
                    // generated from the row id, so it is never something the person typed;
                    // display_name is the cleaned name they gave it. ref is how the agent and
                    // the person talk about it ("A1"), numbered per conversation and never
                    // reused, so removed_at keeps the row after the file is deleted and
                    // the history can still show that a file was there. text_name is the
                    // plain-text copy of a Word file.
                    'CREATE TABLE attachments (
                        id              INTEGER PRIMARY KEY AUTOINCREMENT,
                        conversation_id INTEGER NOT NULL REFERENCES conversations(id) ON DELETE CASCADE,
                        turn_id         INTEGER NULL REFERENCES turns(id) ON DELETE SET NULL,
                        user_id         INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                        ref             TEXT    NOT NULL,
                        display_name    TEXT    NOT NULL,
                        stored_name     TEXT    NOT NULL,
                        text_name       TEXT    NULL,
                        ext             TEXT    NOT NULL,
                        kind            TEXT    NOT NULL CHECK (kind IN (\'image\', \'pdf\', \'docx\', \'text\')),
                        bytes           INTEGER NOT NULL,
                        sha256          TEXT    NOT NULL,
                        created_at      INTEGER NOT NULL,
                        removed_at      INTEGER NULL,
                        UNIQUE (conversation_id, ref)
                    )',
                    'CREATE INDEX attachments_turn ON attachments(conversation_id, turn_id)',
                ],
            ],
            4 => [
                'name' => 'page-context',
                'sql' => [
                    // Where the person was when they asked, sent by the drawer on the website's
                    // own pages: the page's address and title, and an element they pointed at.
                    // JSON, cleaned and capped by Handler::pageContext(). It is a hint for the
                    // agent and is never used to decide which file may be written.
                    'ALTER TABLE turns ADD COLUMN context TEXT NULL',
                ],
            ],
            5 => [
                'name' => 'change-title-and-checks',
                'sql' => [
                    // A short name for the change, written by the agent with its plan and shown
                    // in History and as the first line of the commit. Plain text, capped.
                    'ALTER TABLE changes ADD COLUMN title TEXT NULL',
                    // What the checks before Approve found (php -l, JSON, XML), as JSON written
                    // by SyntaxCheck when the proposal was made. Approve runs them again.
                    'ALTER TABLE changes ADD COLUMN checks TEXT NULL',
                ],
            ],
            6 => [
                'name' => 'settings',
                'sql' => [
                    // Settings the owner changes in the interface rather than in config.php:
                    // the model (one of Handler::MODELS) and notes for Claude sent with every
                    // request. One row per name; updated_by is the user who last saved it.
                    'CREATE TABLE settings (
                        name       TEXT    PRIMARY KEY,
                        value      TEXT    NOT NULL,
                        updated_at INTEGER NOT NULL,
                        updated_by INTEGER NULL REFERENCES users(id) ON DELETE SET NULL
                    )',
                ],
            ],
            7 => [
                'name' => 'change-replaces',
                'sql' => [
                    // "Ask for a change" from a review makes a new change that starts from the
                    // waiting one. This names the change it replaces; that one is retired when
                    // the new one is ready for review.
                    'ALTER TABLE changes ADD COLUMN replaces INTEGER NULL',
                ],
            ],
            8 => [
                'name' => 'usage-and-saved-requests',
                'sql' => [
                    // What a request cost, from the CLI's own result line: tokens, steps,
                    // seconds and its own cost estimate, as JSON. NULL for older requests.
                    'ALTER TABLE turns ADD COLUMN usage TEXT NULL',
                    // Requests a person keeps to send again. Each person sees only their own.
                    'CREATE TABLE saved_requests (
                        id         INTEGER PRIMARY KEY AUTOINCREMENT,
                        user_id    INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                        title      TEXT    NOT NULL,
                        body       TEXT    NOT NULL,
                        created_at INTEGER NOT NULL
                    )',
                    'CREATE INDEX saved_requests_user ON saved_requests(user_id)',
                ],
            ],
            9 => [
                'name' => 'conversation-pin-and-archive',
                'sql' => [
                    // A person can pin a conversation to the top of the list, or archive it out
                    // of the way. Archived conversations are kept and stay searchable.
                    'ALTER TABLE conversations ADD COLUMN pinned INTEGER NOT NULL DEFAULT 0',
                    'ALTER TABLE conversations ADD COLUMN archived_at INTEGER NULL',
                ],
            ],
            10 => [
                'name' => 'replaced-version-diff',
                'sql' => [
                    // When "Ask for a change" replaces a waiting version, that version's diff is
                    // kept here (JSON, capped), so the new version can be compared with it.
                    'ALTER TABLE changes ADD COLUMN diff_snapshot TEXT NULL',
                    // A note the person keeps on a change for the record ("agreed with Sam by
                    // phone"). Shown in History, the receipt and the change log.
                    'ALTER TABLE changes ADD COLUMN note TEXT NULL',
                ],
            ],
            11 => [
                'name' => 'page-content-in-changes',
                'sql' => [
                    // Words changed in the CMS's own page content ("Edit on the page"), one row
                    // per page and field: the whole value before and after, so Approve can check
                    // nobody changed the page since, and Undo can put it back. `ref` is the
                    // CMS's own address for it (page/12/content); `path` is how the change lists
                    // it beside its files (wordpress:page/12/content).
                    'CREATE TABLE change_content (
                        id            INTEGER PRIMARY KEY AUTOINCREMENT,
                        change_id     INTEGER NOT NULL REFERENCES changes(id) ON DELETE CASCADE,
                        cms           TEXT    NOT NULL,
                        ref           TEXT    NOT NULL,
                        path          TEXT    NOT NULL,
                        label         TEXT    NOT NULL,
                        url           TEXT    NOT NULL DEFAULT \'\',
                        before_value  TEXT    NOT NULL,
                        after_value   TEXT    NOT NULL,
                        before_sha    TEXT    NOT NULL,
                        after_sha     TEXT    NOT NULL,
                        shown         TEXT    NOT NULL DEFAULT \'[]\'
                    )',
                    'CREATE INDEX change_content_change ON change_content(change_id)',
                    // The words as the page showed them before and after each edit made on the
                    // page (JSON pairs), for the preview to swap in the browser.
                    'ALTER TABLE changes ADD COLUMN page_text TEXT NULL',
                ],
            ],
            12 => [
                'name' => 'change-context',
                'sql' => [
                    // Where the person was when they made a change without Claude (a text fix,
                    // edits on the page): the page's address and title, as turns.context holds
                    // them for a request to Claude. History's "Asked on" reads it.
                    'ALTER TABLE changes ADD COLUMN context TEXT NULL',
                ],
            ],
            13 => [
                'name' => 'change-items',
                'sql' => [
                    // What a change does, one line per thing a visitor will notice, in the
                    // agent's plain words (its CHANGES list), as JSON. The review leads with it,
                    // so nobody has to read the code to know what they are publishing.
                    'ALTER TABLE changes ADD COLUMN items TEXT NULL',
                ],
            ],
            14 => [
                'name' => 'schedules-shares-outbox',
                'sql' => [
                    // Publish later and undo later. The daemon's timer acts at these times as
                    // the person who set them (scheduled_by), with every check a press would
                    // run. A failed attempt clears the time and keeps the reason.
                    'ALTER TABLE changes ADD COLUMN publish_at INTEGER NULL',
                    'ALTER TABLE changes ADD COLUMN undo_at INTEGER NULL',
                    'ALTER TABLE changes ADD COLUMN scheduled_by INTEGER NULL',
                    // The files chosen and the large-change tick, as the person gave them when
                    // they scheduled the publish, so the timer publishes what they reviewed.
                    'ALTER TABLE changes ADD COLUMN schedule_files TEXT NULL',
                    'ALTER TABLE changes ADD COLUMN schedule_confirm_large INTEGER NOT NULL DEFAULT 0',
                    'ALTER TABLE changes ADD COLUMN schedule_error TEXT NULL',
                    // "Try it live": the undo time was set at publish, until the person keeps it.
                    'ALTER TABLE changes ADD COLUMN trial INTEGER NOT NULL DEFAULT 0',
                    // A change handed to the owner to publish. Only that person, besides the
                    // one who asked, may then publish or reject it.
                    'ALTER TABLE changes ADD COLUMN handed_to INTEGER NULL',
                    'ALTER TABLE changes ADD COLUMN handed_at INTEGER NULL',
                    'CREATE INDEX changes_publish_at ON changes(publish_at)',
                    'CREATE INDEX changes_undo_at ON changes(undo_at)',

                    // A link that shows a waiting change to someone without an account. Only
                    // the SHA-256 of the link's secret is kept.
                    'CREATE TABLE shares (
                        id          INTEGER PRIMARY KEY AUTOINCREMENT,
                        change_id   INTEGER NOT NULL REFERENCES changes(id) ON DELETE CASCADE,
                        token_hash  TEXT    NOT NULL UNIQUE,
                        created_by  INTEGER NULL REFERENCES users(id) ON DELETE SET NULL,
                        created_at  INTEGER NOT NULL,
                        expires_at  INTEGER NOT NULL,
                        revoked_at  INTEGER NULL,
                        views       INTEGER NOT NULL DEFAULT 0
                    )',
                    'CREATE INDEX shares_change ON shares(change_id)',
                    'CREATE TABLE share_answers (
                        id          INTEGER PRIMARY KEY AUTOINCREMENT,
                        share_id    INTEGER NOT NULL REFERENCES shares(id) ON DELETE CASCADE,
                        change_id   INTEGER NOT NULL REFERENCES changes(id) ON DELETE CASCADE,
                        verdict     TEXT    NOT NULL CHECK (verdict IN (\'yes\', \'no\')),
                        name        TEXT    NOT NULL DEFAULT \'\',
                        comment     TEXT    NOT NULL DEFAULT \'\',
                        at          INTEGER NOT NULL,
                        seen_at     INTEGER NULL
                    )',
                    'CREATE INDEX share_answers_change ON share_answers(change_id)',

                    // Messages for the owner's notification address, sent by the timer so a
                    // slow address never slows a person down.
                    'CREATE TABLE outbox (
                        id          INTEGER PRIMARY KEY AUTOINCREMENT,
                        event       TEXT    NOT NULL,
                        body        TEXT    NOT NULL,
                        created_at  INTEGER NOT NULL,
                        attempts    INTEGER NOT NULL DEFAULT 0,
                        next_at     INTEGER NOT NULL,
                        sent_at     INTEGER NULL,
                        last_error  TEXT    NULL
                    )',
                    'CREATE INDEX outbox_next ON outbox(sent_at, next_at)',
                ],
            ],
            15 => [
                'name' => 'to-do-list-and-end-days',
                'sql' => [
                    // Jobs a person means to ask for later, each person's own.
                    'CREATE TABLE todos (
                        id         INTEGER PRIMARY KEY AUTOINCREMENT,
                        user_id    INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                        body       TEXT    NOT NULL,
                        page       TEXT    NULL,
                        created_at INTEGER NOT NULL,
                        done_at    INTEGER NULL
                    )',
                    'CREATE INDEX todos_user ON todos(user_id, done_at)',
                    // The day a notice comes down by itself, who set it, and which notice it is
                    // (a hash of its markup), so a different one is never taken down.
                    'ALTER TABLE changes ADD COLUMN ends_at INTEGER NULL',
                    'ALTER TABLE changes ADD COLUMN ends_by INTEGER NULL',
                    'ALTER TABLE changes ADD COLUMN ends_mark TEXT NULL',
                    'CREATE INDEX changes_ends_at ON changes(ends_at)',
                ],
            ],
            16 => [
                'name' => 'restore-points-and-job-places',
                'sql' => [
                    // A named moment to go back to. Nothing is copied: going back undoes what
                    // was published after it.
                    'CREATE TABLE restore_points (
                        id         INTEGER PRIMARY KEY AUTOINCREMENT,
                        user_id    INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                        title      TEXT    NOT NULL,
                        created_at INTEGER NOT NULL
                    )',
                    // Where on its page a job is: a selector, and the words there.
                    'ALTER TABLE todos ADD COLUMN spot TEXT NULL',
                    'ALTER TABLE todos ADD COLUMN spot_words TEXT NULL',
                ],
            ],
            17 => [
                'name' => 'mcp-keys',
                'sql' => [
                    // A key that lets an AI app (Claude Code, Cursor) work with this site over
                    // MCP as one person. Only a hash of the key is kept: the key itself is shown
                    // once. `can` is 'read' (look only) or 'propose' (look and suggest changes,
                    // which wait for review like any other change).
                    'CREATE TABLE mcp_keys (
                        id           INTEGER PRIMARY KEY AUTOINCREMENT,
                        user_id      INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                        name         TEXT    NOT NULL,
                        key_hash     TEXT    NOT NULL UNIQUE,
                        hint         TEXT    NOT NULL,
                        can          TEXT    NOT NULL CHECK (can IN (\'read\', \'propose\')),
                        created_at   INTEGER NOT NULL,
                        last_used_at INTEGER NULL
                    )',
                    'CREATE INDEX mcp_keys_user ON mcp_keys(user_id)',
                ],
            ],
            18 => [
                'name' => 'new_pages_and_steps',
                'sql' => [
                    // A page made for this change: '' for words changed in a page, 'publish' when
                    // the change puts the page on the site, 'draft' when it (an Undo) takes it off.
                    "ALTER TABLE change_content ADD COLUMN made TEXT NOT NULL DEFAULT ''",
                    // The SHA-256 of the title and content that were reviewed, as JSON.
                    "ALTER TABLE change_content ADD COLUMN hold TEXT NOT NULL DEFAULT ''",
                    // The files of the new pages a plan makes, one name per line.
                    "ALTER TABLE changes ADD COLUMN page_plan TEXT NOT NULL DEFAULT ''",
                    // Pictures put in the CMS's media library for a change, taken out again if
                    // the change is rejected.
                    'CREATE TABLE change_media (
                        id        INTEGER PRIMARY KEY AUTOINCREMENT,
                        change_id INTEGER NOT NULL REFERENCES changes(id) ON DELETE CASCADE,
                        media_id  INTEGER NOT NULL,
                        url       TEXT    NOT NULL
                    )',
                    'CREATE INDEX change_media_change ON change_media(change_id)',
                    // A large request as a list of steps, each its own change.
                    'CREATE TABLE jobs (
                        id              INTEGER PRIMARY KEY AUTOINCREMENT,
                        conversation_id INTEGER NOT NULL REFERENCES conversations(id) ON DELETE CASCADE,
                        title           TEXT    NOT NULL,
                        request         TEXT    NOT NULL,
                        stopped_at      INTEGER,
                        created_at      INTEGER NOT NULL
                    )',
                    'CREATE INDEX jobs_conversation ON jobs(conversation_id)',
                    'CREATE TABLE job_steps (
                        id        INTEGER PRIMARY KEY AUTOINCREMENT,
                        job_id    INTEGER NOT NULL REFERENCES jobs(id) ON DELETE CASCADE,
                        position  INTEGER NOT NULL,
                        title     TEXT    NOT NULL,
                        change_id INTEGER REFERENCES changes(id) ON DELETE SET NULL,
                        skipped   INTEGER NOT NULL DEFAULT 0
                    )',
                    'CREATE INDEX job_steps_job ON job_steps(job_id)',
                    // The step a turn plans or makes.
                    'ALTER TABLE turns ADD COLUMN step_id INTEGER REFERENCES job_steps(id) ON DELETE SET NULL',
                ],
            ],
            19 => [
                'name' => 'pull_requests',
                'sql' => [
                    // A change sent to the project's own repository. busy_since is when a process
                    // started working on it, 0 when none is. pushed is the commit Webgentic sent and sha
                    // the one the host has: checks (JSON, as PullHost gives it) count when they are one.
                    "CREATE TABLE change_pulls (
                        change_id   INTEGER PRIMARY KEY REFERENCES changes(id) ON DELETE CASCADE,
                        repo        TEXT    NOT NULL DEFAULT '',
                        number      INTEGER NOT NULL DEFAULT 0,
                        url         TEXT    NOT NULL DEFAULT '',
                        branch      TEXT    NOT NULL DEFAULT '',
                        paths       TEXT    NOT NULL DEFAULT '[]',
                        fingerprint TEXT    NOT NULL DEFAULT '',
                        pushed      TEXT    NOT NULL DEFAULT '',
                        sha         TEXT    NOT NULL DEFAULT '',
                        state       TEXT    NOT NULL DEFAULT '',
                        checks      TEXT    NOT NULL DEFAULT '[]',
                        checked_at  INTEGER NOT NULL DEFAULT 0,
                        busy_since  INTEGER NOT NULL DEFAULT 0,
                        error       TEXT    NOT NULL DEFAULT ''
                    )",
                ],
            ],
            20 => [
                'name' => 'kept_pictures',
                'sql' => [
                    // The file a waiting picture is kept in, outside the website, until Publish: see
                    // KeptPictures. '' for one that has its public address already.
                    "ALTER TABLE change_media ADD COLUMN kept TEXT NOT NULL DEFAULT ''",
                ],
            ],
            21 => [
                'name' => 'site_reports',
                'sql' => [
                    // Kept a report of the whole-site check for each person. Nothing uses this table
                    // now: it stays because the steps an install has been through never change.
                    'CREATE TABLE site_reports (
                        user_id INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
                        made_at INTEGER NOT NULL,
                        body    TEXT    NOT NULL
                    )',
                ],
            ],
            22 => [
                'name' => 'step_changes',
                'sql' => [
                    // The page a step is about, '' when nobody said; whether the owner marked its
                    // draft to publish; and the place of the step it needs, 0 for none.
                    "ALTER TABLE job_steps ADD COLUMN page TEXT NOT NULL DEFAULT ''",
                    'ALTER TABLE job_steps ADD COLUMN kept INTEGER NOT NULL DEFAULT 0',
                    'ALTER TABLE job_steps ADD COLUMN after_position INTEGER NOT NULL DEFAULT 0',
                    // A list from before the update stays a chain.
                    'UPDATE job_steps SET after_position = position - 1',
                ],
            ],
            23 => [
                'name' => 'turns_recorded',
                'sql' => [
                    // 1 for a turn answered from the demo's recordings and not by an AI: see
                    // RecordedAnswers. The server sets it as the turn starts; no request can.
                    'ALTER TABLE turns ADD COLUMN recorded INTEGER NOT NULL DEFAULT 0',
                ],
            ],
            24 => [
                'name' => 'jobs_example',
                'sql' => [
                    // The product whose description a list over products is written like, 0 for none.
                    'ALTER TABLE jobs ADD COLUMN example INTEGER NOT NULL DEFAULT 0',
                ],
            ],
            25 => [
                'name' => 'schedule_yes',
                'sql' => [
                    // What the person said yes to when they set the time (Seo\AskFirst), as JSON, so
                    // the timer publishes that and nothing they were not asked about.
                    'ALTER TABLE changes ADD COLUMN schedule_yes TEXT NULL',
                ],
            ],
            26 => [
                'name' => 'improve_and_proof',
                'sql' => [
                    // One run of a skill (Bridge\ImproveTools): how far it is while it runs, and its
                    // report as JSON once it is done. page '' is the whole site, user_id 0 the timer.
                    'CREATE TABLE IF NOT EXISTS improve_runs (
                        id         INTEGER PRIMARY KEY AUTOINCREMENT,
                        skill      TEXT    NOT NULL,
                        scope      TEXT    NOT NULL,
                        page       TEXT    NOT NULL DEFAULT \'\',
                        user_id    INTEGER NOT NULL DEFAULT 0,
                        private    INTEGER NOT NULL DEFAULT 1,
                        state      TEXT    NOT NULL,
                        step       TEXT    NOT NULL DEFAULT \'\',
                        line       TEXT    NOT NULL DEFAULT \'\',
                        pictures   TEXT    NOT NULL DEFAULT \'[]\',
                        taken      INTEGER NOT NULL DEFAULT 0,
                        pid        INTEGER NOT NULL DEFAULT 0,
                        beat       INTEGER NOT NULL DEFAULT 0,
                        created_at INTEGER NOT NULL,
                        started_at INTEGER NOT NULL DEFAULT 0,
                        ended_at   INTEGER NOT NULL DEFAULT 0,
                        seen       INTEGER NOT NULL DEFAULT 0,
                        report     TEXT    NULL,
                        error      TEXT    NOT NULL DEFAULT \'\'
                    )',
                    'CREATE INDEX IF NOT EXISTS improve_runs_skill ON improve_runs (skill, page, state)',
                    // What a person did with a finding: asked for it, put it aside, or called it done.
                    'CREATE TABLE IF NOT EXISTS improve_marks (
                        run_id          INTEGER NOT NULL,
                        finding         TEXT    NOT NULL,
                        state           TEXT    NOT NULL,
                        conversation_id INTEGER NOT NULL DEFAULT 0,
                        user_id         INTEGER NOT NULL DEFAULT 0,
                        at              INTEGER NOT NULL,
                        PRIMARY KEY (run_id, finding)
                    )',
                    // The second look at a change the AI made (Bridge\ProofTools), as a draft and once live.
                    'CREATE TABLE IF NOT EXISTS proofs (
                        id          INTEGER PRIMARY KEY AUTOINCREMENT,
                        change_id   INTEGER NOT NULL REFERENCES changes(id) ON DELETE CASCADE,
                        kind        TEXT    NOT NULL,
                        state       TEXT    NOT NULL,
                        step        TEXT    NOT NULL DEFAULT \'\',
                        fingerprint TEXT    NOT NULL DEFAULT \'\',
                        taken       INTEGER NOT NULL DEFAULT 0,
                        beat        INTEGER NOT NULL DEFAULT 0,
                        created_at  INTEGER NOT NULL,
                        ended_at    INTEGER NOT NULL DEFAULT 0,
                        result      TEXT    NULL,
                        error       TEXT    NOT NULL DEFAULT \'\'
                    )',
                    'CREATE INDEX IF NOT EXISTS proofs_change ON proofs (change_id, kind)',
                ],
            ],
            27 => [
                'name' => 'plans',
                'sql' => [
                    // One request as one plan: groups, and in each the things to change (Bridge\PlanTools).
                    // What became of an item that was made is read from its change, never stored here.
                    'CREATE TABLE IF NOT EXISTS plans (
                        id              INTEGER PRIMARY KEY AUTOINCREMENT,
                        conversation_id INTEGER NOT NULL REFERENCES conversations(id) ON DELETE CASCADE,
                        turn_id         INTEGER NOT NULL DEFAULT 0,
                        title           TEXT    NOT NULL,
                        request         TEXT    NOT NULL,
                        state           TEXT    NOT NULL DEFAULT \'ready\',
                        why             TEXT    NOT NULL DEFAULT \'\',
                        you             TEXT    NOT NULL DEFAULT \'[]\',
                        worker          TEXT    NOT NULL DEFAULT \'\',
                        beat            INTEGER NOT NULL DEFAULT 0,
                        created_at      INTEGER NOT NULL
                    )',
                    'CREATE TABLE IF NOT EXISTS plan_groups (
                        id       INTEGER PRIMARY KEY AUTOINCREMENT,
                        plan_id  INTEGER NOT NULL REFERENCES plans(id) ON DELETE CASCADE,
                        position INTEGER NOT NULL,
                        name     TEXT    NOT NULL,
                        why      TEXT    NOT NULL DEFAULT \'\',
                        how      TEXT    NOT NULL DEFAULT \'\',
                        off      TEXT    NOT NULL DEFAULT \'\',
                        ticked   INTEGER NOT NULL DEFAULT 1,
                        stop     INTEGER NOT NULL DEFAULT 0
                    )',
                    'CREATE INDEX IF NOT EXISTS plan_groups_plan ON plan_groups(plan_id)',
                    // A draft of a plan made on top of an earlier draft that is not published yet.
                    'CREATE TABLE IF NOT EXISTS change_under (
                        change_id INTEGER PRIMARY KEY REFERENCES changes(id) ON DELETE CASCADE,
                        under_id  INTEGER NOT NULL REFERENCES changes(id) ON DELETE CASCADE
                    )',
                    'CREATE TABLE IF NOT EXISTS plan_items (
                        id        INTEGER PRIMARY KEY AUTOINCREMENT,
                        group_id  INTEGER NOT NULL REFERENCES plan_groups(id) ON DELETE CASCADE,
                        ref       TEXT    NOT NULL,
                        label     TEXT    NOT NULL DEFAULT \'\',
                        line      TEXT    NOT NULL DEFAULT \'\',
                        state     TEXT    NOT NULL DEFAULT \'todo\',
                        why       TEXT    NOT NULL DEFAULT \'\',
                        print     TEXT    NOT NULL DEFAULT \'\',
                        change_id INTEGER REFERENCES changes(id) ON DELETE SET NULL
                    )',
                    'CREATE INDEX IF NOT EXISTS plan_items_group ON plan_items(group_id, state)',
                ],
            ],
            28 => [
                'name' => 'images',
                'sql' => [
                    // Pictures made from words (Bridge\ImageTools). The picture itself is an upload.
                    'CREATE TABLE IF NOT EXISTS images (
                        id         INTEGER PRIMARY KEY AUTOINCREMENT,
                        user_id    INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                        service    TEXT    NOT NULL,
                        words      TEXT    NOT NULL,
                        shape      TEXT    NOT NULL,
                        state      TEXT    NOT NULL,
                        taken      INTEGER NOT NULL DEFAULT 0,
                        upload_id  TEXT    NOT NULL DEFAULT \'\',
                        error      TEXT    NOT NULL DEFAULT \'\',
                        created_at INTEGER NOT NULL,
                        ended_at   INTEGER NOT NULL DEFAULT 0
                    )',
                    'CREATE INDEX IF NOT EXISTS images_time ON images(created_at)',
                ],
            ],
        ];
    }

    /**
     * Apply every migration newer than the recorded version.
     *
     * @return list<string> Names of the migrations applied, for the CLI to print.
     */
    public static function run(Database $db): array
    {
        $db->execute(
            'CREATE TABLE IF NOT EXISTS schema_version (
                version    INTEGER PRIMARY KEY,
                name       TEXT    NOT NULL,
                applied_at INTEGER NOT NULL
            )'
        );

        $row = $db->selectOne('SELECT MAX(version) AS v FROM schema_version');
        $current = (int) ($row['v'] ?? 0);
        $applied = [];

        foreach (self::all() as $version => $migration) {
            if ($version <= $current) {
                continue;
            }

            // One transaction per migration, so a failure leaves no half-applied schema.
            $db->transaction(static function () use ($db, $version, $migration): void {
                foreach ($migration['sql'] as $statement) {
                    $db->execute($statement);
                }
                $db->execute(
                    'INSERT INTO schema_version (version, name, applied_at) VALUES (?, ?, ?)',
                    [$version, $migration['name'], time()]
                );
            });

            $applied[] = sprintf('%03d_%s', $version, $migration['name']);
        }

        return $applied;
    }

    public static function version(Database $db): int
    {
        $exists = $db->selectOne(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'schema_version'"
        );

        if ($exists === null) {
            return 0;
        }

        $row = $db->selectOne('SELECT MAX(version) AS v FROM schema_version');

        return (int) ($row['v'] ?? 0);
    }
}
