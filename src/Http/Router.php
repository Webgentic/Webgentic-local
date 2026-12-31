<?php

declare(strict_types=1);

namespace Webgentic\Local\Http;

/**
 * The route table, as data.
 *
 * The table is data so that a test can read it. tests/Security/RouteMatrixTest.php walks it,
 * requests every route without a session and checks the status of each. It also checks that
 * no route except the claim route is marked `creates_user`, so adding a sign-up endpoint
 * fails the suite.
 *
 * Every route declares its own auth requirement. There is no "protect everything except" list,
 * so a new route that forgets to declare one is not left open by accident.
 */
final class Router
{
    public const AUTH_REQUIRED = 'required';
    public const AUTH_PUBLIC = 'public';
    /** Reachable only while the install is unclaimed. 404 afterwards. */
    public const AUTH_PRECLAIM = 'preclaim';
    /**
     * An AI app over MCP: no session and no cookie, a key in the Authorization header that the
     * daemon checks on every call. 404 until the install is claimed, 401 without a known key.
     */
    public const AUTH_KEY = 'key';

    /**
     * @var list<array{
     *     method: string,
     *     pattern: string,
     *     handler: string,
     *     auth: string,
     *     csrf: bool,
     *     creates_user: bool
     * }>
     */
    private array $routes;

    public function __construct()
    {
        $this->routes = [
            // --- Public: reachable without a session --------------------------------------
            self::route('GET', '/', 'index', self::AUTH_PUBLIC),
            // The only sign-up there is: it makes the first account, the owner's. It needs the code
            // the installer printed, the code works once, and the route answers 404 after that.
            self::route('POST', '/auth/claim', 'claim', self::AUTH_PRECLAIM, false, true),

            // A share link: a waiting change in words for someone without an account, and their
            // answer. The secret in the address is the only permission; it reads, never writes
            // to the site, and stops working at its time limit or when it is stopped.
            self::route('GET', '/share/{token}', 'shareView', self::AUTH_PUBLIC),
            self::route('POST', '/share/{token}', 'shareAnswer', self::AUTH_PUBLIC),

            // An AI app (Claude Code, Cursor) over MCP, with a key a person made in Settings.
            // The daemon checks the key; nothing is published from here. GET answers 405: this
            // server sends nothing unasked, so it offers no event stream.
            self::route('POST', '/mcp', 'mcp', self::AUTH_KEY),
            self::route('GET', '/mcp', 'mcpStream', self::AUTH_KEY),

            // --- Sign-in ------------------------------------------------------------------
            self::route('POST', '/auth/login', 'login', self::AUTH_PUBLIC),
            self::route('GET', '/auth/cms/start', 'cmsStart', self::AUTH_PUBLIC),
            self::route('GET', '/auth/cms/callback', 'cmsCallback', self::AUTH_PUBLIC),
            self::route('POST', '/auth/logout', 'logout', self::AUTH_REQUIRED, true),

            // --- API ----------------------------------------------------------------------
            self::route('GET', '/api/me', 'me', self::AUTH_REQUIRED),
            self::route('GET', '/api/conversations', 'listConversations', self::AUTH_REQUIRED),
            self::route('POST', '/api/conversations', 'createConversation', self::AUTH_REQUIRED, true),
            self::route('GET', '/api/conversations/{id}', 'showConversation', self::AUTH_REQUIRED),
            self::route('POST', '/api/turns', 'startTurn', self::AUTH_REQUIRED, true),
            self::route('GET', '/api/turns/{id}/events', 'turnEvents', self::AUTH_REQUIRED),
            self::route('POST', '/api/turns/{id}/interrupt', 'interruptTurn', self::AUTH_REQUIRED, true),
            // Attached files: a file is announced, sent in pieces, and either named by a turn
            // or removed. A picture that was sent can be fetched back to show in the history.
            self::route('POST', '/api/uploads', 'uploadBegin', self::AUTH_REQUIRED, true),
            self::route('POST', '/api/uploads/{id}/piece', 'uploadPiece', self::AUTH_REQUIRED, true),
            self::route('DELETE', '/api/uploads/{id}', 'uploadDiscard', self::AUTH_REQUIRED, true),
            self::route('GET', '/api/attachments/{id}/preview', 'attachmentPreview', self::AUTH_REQUIRED),
            self::route('GET', '/api/changes', 'listChanges', self::AUTH_REQUIRED),
            // Every change the person asked for, as a CSV file.
            self::route('GET', '/api/change-log', 'changeLog', self::AUTH_REQUIRED),
            self::route('GET', '/api/changes/{id}', 'showChange', self::AUTH_REQUIRED),
            self::route('POST', '/api/changes/{id}/preview', 'previewChange', self::AUTH_REQUIRED, true),
            self::route('POST', '/api/changes/{id}/approve', 'approveChange', self::AUTH_REQUIRED, true),
            self::route('POST', '/api/changes/{id}/reject', 'rejectChange', self::AUTH_REQUIRED, true),
            self::route('POST', '/api/changes/{id}/revert', 'revertChange', self::AUTH_REQUIRED, true),
            // A change as a patch file, for a developer to read or apply elsewhere.
            self::route('GET', '/api/changes/{id}/patch', 'changePatch', self::AUTH_REQUIRED),
            // One file of a change as it reads after the change (?path=, one of its own files).
            self::route('GET', '/api/changes/{id}/file', 'changeFile', self::AUTH_REQUIRED),
            // A change's receipt as Markdown, and what Undo would do to each file before it runs.
            self::route('GET', '/api/changes/{id}/receipt', 'changeReceipt', self::AUTH_REQUIRED),
            self::route('GET', '/api/changes/{id}/undo-check', 'undoCheck', self::AUTH_REQUIRED),
            // The model and the notes for Claude. Anyone signed in reads them; the owner saves.
            self::route('GET', '/api/settings', 'showSettings', self::AUTH_REQUIRED),
            self::route('POST', '/api/settings', 'saveSettings', self::AUTH_REQUIRED, true),
            // Owner tools: clear the site's cache now, and ask whether Claude may use a path.
            self::route('POST', '/api/site/cache', 'clearCache', self::AUTH_REQUIRED, true),
            self::route('GET', '/api/site/cache', 'cacheState', self::AUTH_REQUIRED),
            self::route('POST', '/api/site/path-check', 'pathCheck', self::AUTH_REQUIRED, true),
            // Owner: health checks in the browser, and a support file built from a fixed list.
            self::route('GET', '/api/site/health', 'siteHealth', self::AUTH_REQUIRED),
            self::route('GET', '/api/site/diagnostics', 'siteDiagnostics', self::AUTH_REQUIRED),
            // Sign out every other browser this person is signed in on.
            self::route('POST', '/api/sessions/others', 'endOtherSessions', self::AUTH_REQUIRED, true),
            // Make a picture from words, and ask how far it is. Only where the server has a key for it.
            self::route('POST', '/api/images', 'makeImage', self::AUTH_REQUIRED, true),
            self::route('GET', '/api/images/{id}', 'lookImage', self::AUTH_REQUIRED),
            // Requests a person keeps to send again.
            self::route('GET', '/api/saved', 'listSaved', self::AUTH_REQUIRED),
            self::route('POST', '/api/saved', 'saveSaved', self::AUTH_REQUIRED, true),
            self::route('DELETE', '/api/saved/{id}', 'deleteSaved', self::AUTH_REQUIRED, true),
            self::route('POST', '/api/saved/{id}', 'updateSaved', self::AUTH_REQUIRED, true),
            // A conversation as a Markdown file.
            self::route('GET', '/api/conversations/{id}/export', 'exportConversation', self::AUTH_REQUIRED),
            // Rename, pin or archive a conversation.
            self::route('POST', '/api/conversations/{id}', 'updateConversation', self::AUTH_REQUIRED, true),
            // Tokens used, added up over a day, a week and a month.
            self::route('GET', '/api/usage', 'usageSummary', self::AUTH_REQUIRED),
            // Who uses this install this week (owner only).
            self::route('GET', '/api/people', 'listPeople', self::AUTH_REQUIRED),
            // A new change, waiting for review, that puts the files back as they were before one.
            self::route('POST', '/api/changes/{id}/restore', 'restoreChange', self::AUTH_REQUIRED, true),
            // A note on a change, for the record.
            self::route('POST', '/api/changes/{id}/note', 'noteChange', self::AUTH_REQUIRED, true),
            self::route('POST', '/api/changes/{id}/title', 'renameChange', self::AUTH_REQUIRED, true),
            // Change words on the site without Claude, when they appear in one place.
            self::route('POST', '/api/text-fix', 'textFix', self::AUTH_REQUIRED, true),
            // Edits made on the page itself, as one waiting change, without Claude.
            self::route('POST', '/api/page-edit', 'pageEdit', self::AUTH_REQUIRED, true),
            // Timed publish and undo, going back, handing over, editing by hand, patches.
            self::route('POST', '/api/changes/{id}/schedule', 'scheduleChange', self::AUTH_REQUIRED, true),
            self::route('POST', '/api/changes/{id}/undo-since', 'undoSince', self::AUTH_REQUIRED, true),
            self::route('POST', '/api/changes/{id}/hand-over', 'handOver', self::AUTH_REQUIRED, true),
            self::route('POST', '/api/changes/{id}/edit-file', 'editFile', self::AUTH_REQUIRED, true),
            self::route('POST', '/api/changes/{id}/describe', 'describePicture', self::AUTH_REQUIRED, true),
            self::route('POST', '/api/patch', 'fromPatch', self::AUTH_REQUIRED, true),
            // By pointing at the page, without the AI: a link, a picture, how something looks.
            self::route('POST', '/api/link', 'changeLink', self::AUTH_REQUIRED, true),
            self::route('POST', '/api/picture', 'changePicture', self::AUTH_REQUIRED, true),
            self::route('POST', '/api/look', 'changeLook', self::AUTH_REQUIRED, true),
            self::route('GET', '/api/colours', 'siteColours', self::AUTH_REQUIRED),
            self::route('GET', '/api/todo', 'todoList', self::AUTH_REQUIRED),
            self::route('POST', '/api/todo', 'todoAdd', self::AUTH_REQUIRED, true),
            self::route('POST', '/api/todo/{id}', 'todoUpdate', self::AUTH_REQUIRED, true),
            self::route('DELETE', '/api/todo/{id}', 'todoDelete', self::AUTH_REQUIRED, true),
            // One part of a page (add, move, take out) and the site's fonts.
            self::route('POST', '/api/part', 'changePart', self::AUTH_REQUIRED, true),
            self::route('POST', '/api/part/find', 'findPart', self::AUTH_REQUIRED, true),
            self::route('GET', '/api/fonts', 'siteFonts', self::AUTH_REQUIRED),
            // Pages the CMS keeps in its database, and the pictures it has.
            self::route('GET', '/api/pages', 'sitePages', self::AUTH_REQUIRED),
            self::route('GET', '/api/pictures', 'sitePictures', self::AUTH_REQUIRED),
            self::route('POST', '/api/jobs', 'jobStart', self::AUTH_REQUIRED, true),
            self::route('POST', '/api/jobs/{id}', 'jobUpdate', self::AUTH_REQUIRED, true),
            // What the checks in code suggest, and a plan made from them with no AI.
            self::route('GET', '/api/offers', 'offerList', self::AUTH_REQUIRED),
            self::route('POST', '/api/offers', 'offerPlan', self::AUTH_REQUIRED, true),
            // A plan in groups: read it, and run, stop, publish or undo it.
            self::route('GET', '/api/plans/{id}', 'planShow', self::AUTH_REQUIRED),
            self::route('POST', '/api/plans/{id}', 'planAct', self::AUTH_REQUIRED, true),
            self::route('POST', '/api/changes/{id}/pull', 'changePull', self::AUTH_REQUIRED, true),
            self::route('GET', '/api/points', 'pointList', self::AUTH_REQUIRED),
            self::route('POST', '/api/points', 'pointAdd', self::AUTH_REQUIRED, true),
            self::route('DELETE', '/api/points/{id}', 'pointDelete', self::AUTH_REQUIRED, true),
            self::route('POST', '/api/points/{id}/restore', 'pointRestore', self::AUTH_REQUIRED, true),
            self::route('GET', '/api/changes/{id}/shares', 'listShares', self::AUTH_REQUIRED),
            self::route('POST', '/api/changes/{id}/shares', 'createShare', self::AUTH_REQUIRED, true),
            self::route('POST', '/api/changes/{id}/shares/{share}/stop', 'revokeShare', self::AUTH_REQUIRED, true),
            self::route('GET', '/api/report', 'changeReport', self::AUTH_REQUIRED),
            self::route('GET', '/api/site/attention', 'siteAttention', self::AUTH_REQUIRED),
            self::route('GET', '/api/site/map', 'siteProfile', self::AUTH_REQUIRED),
            self::route('POST', '/api/site/map', 'refreshSiteProfile', self::AUTH_REQUIRED, true),
            self::route('POST', '/api/site/watch', 'watchNow', self::AUTH_REQUIRED, true),
            self::route('GET', '/api/improve', 'improveList', self::AUTH_REQUIRED),
            self::route('POST', '/api/improve', 'improveStart', self::AUTH_REQUIRED, true),
            self::route('POST', '/api/improve/monthly', 'improveMonthly', self::AUTH_REQUIRED, true),
            self::route('POST', '/api/improve/profile', 'profileSave', self::AUTH_REQUIRED, true),
            self::route('GET', '/api/improve/{id}', 'improveShow', self::AUTH_REQUIRED),
            self::route('GET', '/api/improve/{id}/picture', 'improvePicture', self::AUTH_REQUIRED),
            self::route('POST', '/api/improve/{id}/stop', 'improveStop', self::AUTH_REQUIRED, true),
            self::route('POST', '/api/improve/{id}/mark', 'improveMark', self::AUTH_REQUIRED, true),
            self::route('GET', '/api/changes/{id}/proof', 'proofShow', self::AUTH_REQUIRED),
            self::route('POST', '/api/changes/{id}/proof', 'proofStart', self::AUTH_REQUIRED, true),
            self::route('GET', '/api/changes/{id}/proof/{proof}/picture', 'proofPicture', self::AUTH_REQUIRED),
            self::route('GET', '/api/health', 'health', self::AUTH_REQUIRED),
            self::route('GET', '/api/claude', 'claudeStatus', self::AUTH_REQUIRED),
            self::route('POST', '/api/claude/login', 'claudeLoginStart', self::AUTH_REQUIRED, true),
            self::route('POST', '/api/claude/login/finish', 'claudeLoginFinish', self::AUTH_REQUIRED, true),
            self::route('POST', '/api/claude/login/cancel', 'claudeLoginCancel', self::AUTH_REQUIRED, true),
            self::route('POST', '/api/claude/logout', 'claudeLogout', self::AUTH_REQUIRED, true),
            // Keys for AI apps: a person's own, and the owner removes anyone's.
            self::route('GET', '/api/mcp-keys', 'mcpKeys', self::AUTH_REQUIRED),
            self::route('POST', '/api/mcp-keys', 'mcpKeyAdd', self::AUTH_REQUIRED, true),
            self::route('DELETE', '/api/mcp-keys/{id}', 'mcpKeyRemove', self::AUTH_REQUIRED, true),
        ];
    }

    /**
     * @return array{
     *     method: string, pattern: string, handler: string, auth: string,
     *     csrf: bool, creates_user: bool
     * }
     */
    private static function route(
        string $method,
        string $pattern,
        string $handler,
        string $auth,
        bool $csrf = false,
        bool $createsUser = false
    ): array {
        return [
            'method' => $method,
            'pattern' => $pattern,
            'handler' => $handler,
            'auth' => $auth,
            'csrf' => $csrf,
            'creates_user' => $createsUser,
        ];
    }

    /** @return list<array<string, mixed>> The whole table, for the test to walk. */
    public function routes(): array
    {
        return $this->routes;
    }

    /**
     * Match a method and path.
     *
     * @return array{route: array<string, mixed>, params: array<string, string>}|null
     */
    public function match(string $method, string $path): ?array
    {
        $path = '/' . trim($path, '/');

        foreach ($this->routes as $route) {
            if ($route['method'] !== $method) {
                continue;
            }

            $params = self::matchPattern($route['pattern'], $path);

            if ($params !== null) {
                return ['route' => $route, 'params' => $params];
            }
        }

        // A path that exists under a different method answers 404, not 405. A 405 would
        // confirm that the path exists.
        return null;
    }

    /**
     * @return array<string, string>|null Null when the pattern does not match.
     */
    private static function matchPattern(string $pattern, string $path): ?array
    {
        if (!str_contains($pattern, '{')) {
            return $pattern === $path ? [] : null;
        }

        $patternParts = explode('/', trim($pattern, '/'));
        $pathParts = explode('/', trim($path, '/'));

        if (count($patternParts) !== count($pathParts)) {
            return null;
        }

        $params = [];

        foreach ($patternParts as $i => $part) {
            if (str_starts_with($part, '{') && str_ends_with($part, '}')) {
                $name = substr($part, 1, -1);
                $value = $pathParts[$i];

                if ($value === '') {
                    return null;
                }

                $params[$name] = $value;
                continue;
            }

            if ($part !== $pathParts[$i]) {
                return null;
            }
        }

        return $params;
    }
}
