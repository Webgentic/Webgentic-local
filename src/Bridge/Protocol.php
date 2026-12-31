<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use Webgentic\Local\Support\Json;

/**
 * The messages the web tier and the daemon exchange: a fixed list of verbs over one socket.
 *
 * The web tier mostly names a conversation, a turn, a change or a decision. A few verbs carry
 * a file's path, a filename or a patch: the daemon checks each of those itself and takes none
 * on the web tier's word. It never sends command arguments or a shell string. If an attacker
 * takes over the web tier, they can call the verbs below as a user they can sign in as, and
 * nothing more.
 *
 * The daemon refuses a verb that is not in VERBS before it reads the payload. A new
 * capability therefore needs an edit here and in the handler.
 *
 * Each frame carries an HMAC of its body. On the Unix transport the socket's 0660 group
 * ownership is the main boundary and the HMAC is a second check. On the TCP development
 * transport the HMAC is the only check, so that transport refuses to start unless
 * bridge.allow_tcp is true.
 */
final class Protocol
{
    /** The longest reply line the web tier reads: a 5 MB download is 7 MB once in base64. */
    public const REPLY_MAX = 8 * 1024 * 1024;

    /**
     * The most bytes one upload piece may carry. A frame is one line of at most 4 MiB, and a
     * piece travels as base64 (a third larger) with a small envelope, so 2 MiB fits with room
     * to spare. The web tier may ask the browser for smaller pieces, never larger.
     */
    public const MAX_PIECE_BYTES = 2097152;

    /**
     * @var list<string>
     */
    public const VERBS = [
        // Sign-in. The web tier has no database handle, so even a cookie lookup is a call.
        'session.resolve',
        'session.destroy',
        'auth.login',
        'auth.claim',
        'auth.claim_state',
        'cms.start',
        'cms.complete',
        // Work.
        'conversation.list',
        'conversation.create',
        'conversation.show',
        'turn.start',
        'turn.events',
        'turn.interrupt',
        // Attached files. A file arrives in pieces; the turn names the finished uploads.
        'upload.begin',
        'upload.piece',
        'upload.discard',
        'attachment.preview',
        // A picture made from words, with the operator's own key. It becomes an upload.
        'image.make',
        'image.look',
        // Changes.
        'change.list',
        'change.show',
        'change.preview',
        'change.approve',
        'change.reject',
        'change.revert',
        'change.patch',
        // One file of a change, whole, as it reads after the change.
        'change.file',
        // The owner's settings: the model and the notes for Claude.
        'settings.show',
        'settings.save',
        'site.clear_cache',
        // Whether the site's cache is still being cleared after a publish.
        'site.cache_state',
        'site.path_check',
        // Other sign-ins, saved requests, export, health, diagnostics, restore.
        'session.end_others',
        'saved.list',
        'saved.save',
        'saved.delete',
        'saved.update',
        'conversation.export',
        'site.health',
        'site.diagnostics',
        'change.restore',
        // Rename, pin and archive a conversation; usage added up.
        'conversation.update',
        'usage.summary',
        // What an undo would do, and a change's receipt.
        'change.undo_check',
        'change.receipt',
        // Every change as a CSV file.
        'change.log',
        // Who uses the install (owner).
        'people.list',
        'change.note',
        // A text fix without Claude.
        'change.text_fix', 'change.page_edit',
        // A new name for a change.
        'change.rename',
        // Timed publish and undo, going back, handing over, editing by hand, patches.
        'change.schedule',
        'change.undo_since',
        'change.hand_over',
        'change.edit_file',
        'change.from_patch',
        // By pointing at the page, without the AI: a link, a picture, a notice on every page.
        'change.link',
        'change.picture',
        'change.describe',
        // How one part of the page looks, a colour, a phone number or an address; the to do list.
        'change.look',
        'site.pages',
        'site.pictures',
        // A large request as a list of steps, each its own change.
        'job.start',
        'job.update',
        // One request as one plan in groups, made by the server.
        'plan.take',
        'plan.show',
        'plan.run',
        'plan.stop',
        'plan.publish',
        'plan.undo',
        // Suggestions and a plan from the checks in code, with no AI.
        'offer.list',
        'offer.plan',
        // The change as a pull request in the project's own repository.
        'change.pull',
        'site.colours',
        'todo.list',
        'todo.add',
        'todo.update',
        'todo.delete',
        // One part of a page (add, move, take out), the site's fonts, restore points.
        'change.part',
        'part.find',
        'site.fonts',
        'point.list',
        'point.add',
        'point.delete',
        'point.restore',
        // Share links (view and answer need no session: the link's secret is the key).
        'share.create',
        'share.revoke',
        'share.list',
        'share.view',
        'share.answer',
        'change.report',
        // The site as a whole.
        'site.attention',
        'site.profile',
        'site.watch',
        // An AI app over MCP: one call with its key (the daemon checks the key, never the web
        // tier), and a person's own keys.
        'mcp.call',
        'mcp.keys',
        'mcp.key_add',
        'mcp.key_remove',
        // Improve: the AI looks at the site and says what to do; and what is known of the business.
        'improve.list',
        'improve.start',
        'improve.show',
        'improve.stop',
        'improve.mark',
        'improve.monthly',
        'improve.picture',
        'profile.save',
        // The second look at a change the AI made, as a draft and once it is live.
        'proof.show',
        'proof.start',
        'proof.picture',
        // Health.
        'claude.status',
        'claude.login_start',
        'claude.login_finish',
        'claude.login_cancel',
        'claude.logout',
        'health',
    ];

    public static function isVerb(string $verb): bool
    {
        return in_array($verb, self::VERBS, true);
    }

    /**
     * Encode one frame: a hex HMAC, a space, one line of JSON, then a newline.
     *
     * Frames are line-delimited because payloads are small and a line is easy to debug with
     * `socat`. JSON escapes newlines inside strings, so a literal newline in the encoded
     * body would break the framing and is treated as an error.
     *
     * @param array<string, mixed> $payload
     */
    public static function encode(string $verb, array $payload, string $secret): string
    {
        $body = Json::encode(['verb' => $verb, 'payload' => $payload]);

        if (str_contains($body, "\n")) {
            throw new \RuntimeException('Encoded frame contains a newline.');
        }

        return hash_hmac('sha256', $body, $secret) . ' ' . $body . "\n";
    }

    /**
     * Decode and authenticate one frame.
     *
     * @return array{verb: string, payload: array<string, mixed>}|null Null on a bad HMAC, a
     *         malformed frame or an unknown verb. The caller must send the same answer for
     *         all three.
     */
    public static function decode(string $line, string $secret): ?array
    {
        $line = rtrim($line, "\r\n");
        $space = strpos($line, ' ');

        if ($space === false || $space !== 64) {
            return null;
        }

        $mac = substr($line, 0, 64);
        $body = substr($line, $space + 1);

        if (!hash_equals(hash_hmac('sha256', $body, $secret), $mac)) {
            return null;
        }

        try {
            $frame = Json::decodeObject($body);
        } catch (\JsonException) {
            return null;
        }

        $verb = isset($frame['verb']) && is_string($frame['verb']) ? $frame['verb'] : '';

        if (!self::isVerb($verb)) {
            return null;
        }

        $payload = isset($frame['payload']) && is_array($frame['payload']) ? $frame['payload'] : [];

        /** @var array<string, mixed> $payload */
        return ['verb' => $verb, 'payload' => $payload];
    }

    /**
     * Encode a reply in the same format as a request frame.
     *
     * @param array<string, mixed> $data
     */
    public static function encodeReply(bool $ok, array $data, string $secret, string $error = ''): string
    {
        $body = Json::encode(['ok' => $ok, 'data' => $data, 'error' => $error]);

        return hash_hmac('sha256', $body, $secret) . ' ' . $body . "\n";
    }

    /**
     * Decode and authenticate a reply. Returns null on a bad HMAC or a malformed reply.
     *
     * @return array{ok: bool, data: array<string, mixed>, error: string}|null
     */
    public static function decodeReply(string $line, string $secret): ?array
    {
        $line = rtrim($line, "\r\n");
        $space = strpos($line, ' ');

        if ($space !== 64) {
            return null;
        }

        $mac = substr($line, 0, 64);
        $body = substr($line, $space + 1);

        if (!hash_equals(hash_hmac('sha256', $body, $secret), $mac)) {
            return null;
        }

        try {
            $reply = Json::decodeObject($body);
        } catch (\JsonException) {
            return null;
        }

        return [
            'ok' => (bool) ($reply['ok'] ?? false),
            'data' => is_array($reply['data'] ?? null) ? $reply['data'] : [],
            'error' => is_string($reply['error'] ?? null) ? $reply['error'] : '',
        ];
    }
}
