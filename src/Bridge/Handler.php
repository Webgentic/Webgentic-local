<?php

declare(strict_types=1);

namespace Webgentic\Local\Bridge;

use RuntimeException;
use Webgentic\Local\Attach\ConversationFiles;
use Webgentic\Local\Attach\FilePolicy;
use Webgentic\Local\Attach\UploadStore;
use Webgentic\Local\Auth\Claim;
use Webgentic\Local\Auth\CmsHandshake;
use Webgentic\Local\Auth\LoginThrottle;
use Webgentic\Local\Auth\SessionStore;
use Webgentic\Local\Auth\UserStore;
use Webgentic\Local\Change\ConflictException;
use Webgentic\Local\Change\DenyList;
use Webgentic\Local\Change\Preview;
use Webgentic\Local\Change\SecretScanner;
use Webgentic\Local\Change\Stage;
use Webgentic\Local\Cli\WebFolder;
use Webgentic\Local\Cms\AdapterInterface;
use Webgentic\Local\Storage\Database;
use Webgentic\Local\Support\Clock;
use Webgentic\Local\Support\Config;
use Webgentic\Local\Support\Logger;
use Webgentic\Local\Vcs\Git;

/**
 * The code behind every bridge verb.
 *
 * This class runs as the agent user, inside the daemon. It opens the database, knows where
 * the Claude credential is, and starts every turn. A turn is one request to the agent: a plan
 * step, then an edit step. The web tier can call only the verbs in Protocol::VERBS.
 *
 * It is a plain class with no framework or container. The traits it uses group related verbs.
 *
 * @phpstan-import-type Record from UploadStore
 */
final class Handler
{
    use ScheduleTools;
    use PeopleTools;
    use SiteTools;
    use HandTools;
    use LookTools;
    use TodoTools;
    use PartTools;
    use FontTools;
    use PointTools;
    use McpTools;
    use PageTools;
    use JobTools;
    use PlanTools;
    use PlanPictureTools;
    use OfferTools;
    use PlanAskTools;
    use PullTools;
    use ProductTools;
    use ShopTools;
    use SeoTools;
    use ImproveTools;
    use ProofTools;
    use SignInTools;
    use ConversationTools;
    use TurnTools;
    use ImageTools;
    use TurnRunTools;
    use PromptTools;
    use ChangeListTools;
    use ReviewTools;
    use PublishTools;
    use UndoTools;
    use TextFixTools;
    use PageEditTools;
    use ContentTools;
    use SettingsTools;
    use UpkeepTools;

    /**
     * Verbs that act for a signed-in person. The web tier forwards the session token from the
     * browser, and the daemon looks up who the caller is. A user id in the payload is ignored.
     */
    private const SIGNED_IN = [
        'conversation.list', 'conversation.create', 'conversation.show',
        'turn.start', 'turn.events', 'turn.interrupt',
        'upload.begin', 'upload.piece', 'upload.discard', 'attachment.preview', 'image.make', 'image.look',
        'change.list', 'change.show', 'change.preview', 'change.approve', 'change.reject', 'change.revert',
        'claude.status', 'claude.login_start', 'claude.login_finish', 'claude.login_cancel', 'claude.logout',
        'settings.show', 'settings.save', 'change.patch',
        'site.clear_cache', 'site.cache_state', 'site.path_check',
        'session.end_others', 'saved.list', 'saved.save', 'saved.delete', 'saved.update', 'conversation.export',
        'site.health', 'site.diagnostics', 'change.restore',
        'conversation.update', 'usage.summary',
        'change.undo_check', 'change.receipt',
        'change.log', 'people.list', 'change.note',
        'change.text_fix', 'change.page_edit', 'change.file', 'change.rename',
        'change.schedule', 'change.undo_since', 'change.hand_over', 'change.edit_file', 'change.from_patch',
        'change.link', 'change.picture',
        'change.look', 'change.describe', 'site.colours',
        'todo.list', 'todo.add', 'todo.update', 'todo.delete',
        'change.part', 'part.find', 'site.fonts', 'site.pages', 'site.pictures',
        'job.start', 'job.update', 'change.pull',
        'plan.take', 'plan.show', 'plan.run', 'plan.stop', 'plan.publish', 'plan.undo', 'offer.list', 'offer.plan',
        'point.list', 'point.add', 'point.delete', 'point.restore',
        'share.create', 'share.revoke', 'share.list', 'change.report',
        'site.attention', 'site.profile', 'site.watch',
        'mcp.keys', 'mcp.key_add', 'mcp.key_remove',
        'improve.list', 'improve.start', 'improve.show', 'improve.stop', 'improve.mark', 'improve.monthly', 'improve.picture', 'profile.save',
        'proof.show', 'proof.start', 'proof.picture',
    ];

    /** Signed-in verbs that change something. They also need the session's CSRF token. */
    private const CHANGES_STATE = [
        'conversation.create', 'turn.start', 'turn.interrupt',
        'upload.begin', 'upload.piece', 'upload.discard', 'image.make',
        'change.preview', 'change.approve', 'change.reject', 'change.revert',
        'claude.login_start', 'claude.login_finish', 'claude.login_cancel', 'claude.logout',
        'settings.save', 'site.clear_cache', 'site.path_check',
        'session.end_others', 'saved.save', 'saved.delete', 'saved.update', 'change.restore',
        'conversation.update', 'change.note',
        'change.text_fix', 'change.page_edit', 'change.rename',
        'change.schedule', 'change.undo_since', 'change.hand_over', 'change.edit_file', 'change.from_patch',
        'change.link', 'change.picture',
        'change.look', 'change.describe', 'job.start', 'job.update', 'change.pull',
        'plan.take', 'plan.run', 'plan.stop', 'plan.publish', 'plan.undo', 'offer.plan',
        'todo.add', 'todo.update', 'todo.delete',
        'change.part', 'part.find', 'point.add', 'point.delete', 'point.restore',
        'share.create', 'share.revoke', 'site.watch',
        'mcp.key_add', 'mcp.key_remove',
        'improve.start', 'improve.stop', 'improve.mark', 'improve.monthly', 'profile.save', 'proof.start',
    ];

    /** Verbs only the install's owner may use. */
    private const OWNER_ONLY = [
        'claude.login_start', 'claude.login_finish', 'claude.login_cancel', 'claude.logout',
        'settings.save', 'site.clear_cache', 'site.path_check',
        'site.health', 'site.diagnostics', 'people.list',
        'site.profile', 'site.watch',
        'improve.monthly', 'profile.save',
    ];

    /** 1 for a change `c` whose turn was a recorded answer of the demo. For one turn: isRecorded(). */
    private const RECORDED_SQL = 'COALESCE((SELECT t.recorded FROM turns t WHERE t.id = c.turn_id), 0)';

    /**
     * The stored context of the page a change (c) was asked on, in SQL: the change's own (a text
     * fix, an edit on the page, an Undo since it kept one), else its turn's, else that of the
     * change it undid (an Undo is asked on no page of its own). An empty one counts as none.
     * One step back only, so that a list stays one query. changeContext() walks as far as it
     * takes, and an Undo stores the page it finds, so one step is usually enough.
     */
    private const CHANGE_OWN_CONTEXT_SQL = 'NULLIF(c.context, \'\'), (SELECT NULLIF(t.context, \'\') FROM turns t WHERE t.id = c.turn_id),
                        (SELECT COALESCE(NULLIF(o.context, \'\'), (SELECT NULLIF(t.context, \'\') FROM turns t WHERE t.id = o.turn_id))
                            FROM changes o WHERE o.reverted_by = c.id ORDER BY o.id LIMIT 1)';

    /**
     * The same, and failing all of those the first page of the change's conversation: the order
     * of changeContext(), for a list of changes read in one query. Only for the reader's own
     * conversations: the first page of somebody else's says nothing about a change handed over.
     */
    private const CHANGE_CONTEXT_SQL = 'COALESCE(' . self::CHANGE_OWN_CONTEXT_SQL . ',
                        (SELECT t.context FROM turns t WHERE t.conversation_id = c.conversation_id AND t.context IS NOT NULL
                            AND t.context <> \'\' ORDER BY t.id LIMIT 1))';

    /**
     * The models the owner can choose in Settings, by the names the claude CLI accepts. The
     * empty name is "whatever Claude Code uses by default" (or agent.model in config.php).
     * Nothing outside this list ever reaches --model.
     */
    public const MODELS = [
        '' => 'The default',
        'sonnet' => 'Sonnet, faster',
        'opus' => 'Opus, the most capable',
    ];

    /**
     * How the AI punctuates what it says, in every plan and every edit. Asked for, not enforced:
     * its words are shown as it wrote them, because a page's own words may hold a dash.
     */
    private const OWN_SENTENCES = "Write your own sentences without em dashes or en dashes: use a comma, a colon or two "
        . "sentences. The site's own words are another matter: where you quote them or change them, keep their "
        . "punctuation, dashes included, unless the owner asks for it to change or the edit needs it.";

    /** The owner's notes for Claude are sent with every request, so they are kept short. */
    public const NOTES_MAX = 4000;

    /** Pages of the site the drawer checks after a publish or an undo, besides the open one. */
    public const CHECK_PATHS_MAX = 5;

    /** A note kept on a change, for the record. */
    public const CHANGE_NOTE_MAX = 500;

    /** The longest name a person may give a change (History shows it on one or two lines). */
    public const CHANGE_TITLE_MAX = 120;

    /** The longest words a text fix without Claude will look for or write. */
    public const TEXT_FIX_MAX = 300;

    /** The most places a text fix offers to choose from; more than this goes to Claude. */
    public const TEXT_FIX_PLACES = 6;

    /** The most characters "Rewrite with AI" takes from the page at once. */
    public const REWRITE_MAX = 2000;

    /** The most places "Change all" changes at once, in the files and the site's pages together. */
    public const TEXT_FIX_EVERYWHERE = 60;

    /** The most edits on the page one Review sends. */
    public const PAGE_EDIT_MAX = 30;

    /** For tests: how the content bridge reaches the website (see ContentBridge). */
    private ?\Closure $contentTransport = null;
    private ?SiteCommands $siteCommands = null;

    /** The most requests a day the owner can allow one person; 0 is no limit. */
    public const DAILY_LIMIT_MAX = 500;

    /** The owner's reason for pausing publishing, shown to everyone who tries to publish. */
    public const PAUSE_REASON_MAX = 200;

    /** Why an Undo or a "Publish again" is not offered, and is refused when it is asked for. */
    private const NOT_KEPT = 'Webgentic kept no copy of all that this change replaced, so it cannot be put back. Nothing was changed.';

    public function __construct(
        private Config $config,
        private Database $db,
        private Clock $clock,
        private Logger $logger,
        private AdapterInterface $adapter,
        private UserStore $users,
        private SessionStore $sessions,
        private LoginThrottle $throttle,
        private Claim $claim,
        private CmsHandshake $cms,
        private Git $git
    ) {
    }

    /**
     * For tests: answer the content bridge's requests without a website. Null uses HTTP.
     *
     * @param \Closure(string, string, array<string, string>): array{status: int, body: string}|null $transport
     */
    public function useContentTransport(?\Closure $transport): void
    {
        $this->contentTransport = $transport;
    }

    /**
     * Dispatch one frame.
     *
     * @param array<string, mixed> $payload
     * @return array{ok: bool, data: array<string, mixed>, error: string}
     */
    public function handle(string $verb, array $payload): array
    {
        try {
            if (in_array($verb, self::SIGNED_IN, true)) {
                $payload = $this->withCaller($verb, $payload);

                if (isset($payload['__refused'])) {
                    return [
                        'ok' => false,
                        'data' => ['unauthenticated' => $payload['__refused'] === 'session'],
                        'error' => $payload['__refused'] === 'session'
                            ? 'Your session has ended. Sign in again.'
                            : 'That request was refused.',
                    ];
                }
            }

            $data = match ($verb) {
                'health' => $this->health(),
                'session.resolve' => $this->sessionResolve($payload),
                'session.destroy' => $this->sessionDestroy($payload),
                'auth.login' => $this->authLogin($payload),
                'auth.claim' => $this->authClaim($payload),
                'auth.claim_state' => $this->authClaimState($payload),
                'cms.start' => $this->cmsStart($payload),
                'cms.complete' => $this->cmsComplete($payload),
                'conversation.list' => $this->conversationList($payload),
                'conversation.create' => $this->conversationCreate($payload),
                'conversation.show' => $this->conversationShow($payload),
                'turn.start' => $this->turnStart($payload),
                'turn.events' => $this->turnEvents($payload),
                'turn.interrupt' => $this->turnInterrupt($payload),
                'upload.begin' => $this->uploadBegin($payload),
                'upload.piece' => $this->uploadPiece($payload),
                'upload.discard' => $this->uploadDiscard($payload),
                'attachment.preview' => $this->attachmentPreview($payload),
                'image.make' => $this->imageMake($payload),
                'image.look' => $this->imageLook($payload),
                'change.list' => $this->changeList($payload),
                'change.show' => $this->changeShow($payload),
                'change.preview' => $this->changePreview($payload),
                'change.approve' => $this->changeApprove($payload),
                'change.reject' => $this->changeReject($payload),
                'change.revert' => $this->changeRevert($payload),
                'change.describe' => $this->changeDescribe($payload),
                'claude.status' => $this->claudeStatus($payload),
                'claude.login_start' => $this->withRecordings($this->claudeLogin()->start()),
                'claude.login_finish' => $this->withRecordings($this->claudeLogin()->finish((string) ($payload['code'] ?? ''))),
                'claude.login_cancel' => $this->withSignInCommand($this->withRecordings($this->claudeLogin()->cancel())),
                'claude.logout' => $this->withSignInCommand($this->withRecordings($this->claudeLogin()->signOut())),
                'settings.show' => $this->settingsShow($payload),
                'settings.save' => $this->settingsSave($payload),
                'change.patch' => $this->changePatch($payload),
                'change.file' => $this->changeFile($payload),
                'site.clear_cache' => $this->siteClearCache($payload),
                'site.cache_state' => $this->siteCommands()->state(),
                'site.path_check' => $this->sitePathCheck($payload),
                'session.end_others' => $this->sessionEndOthers($payload),
                'saved.list' => $this->savedList($payload),
                'saved.save' => $this->savedSave($payload),
                'saved.delete' => $this->savedDelete($payload),
                'saved.update' => $this->savedUpdate($payload),
                'conversation.export' => $this->conversationExport($payload),
                'site.health' => $this->siteHealth(),
                'site.diagnostics' => $this->siteDiagnostics(),
                'change.restore' => $this->changeRestore($payload),
                'conversation.update' => $this->conversationUpdate($payload),
                'usage.summary' => $this->usageSummary($payload),
                'change.undo_check' => $this->changeUndoCheck($payload),
                'change.receipt' => $this->changeReceipt($payload),
                'change.log' => $this->changeLog($payload),
                'people.list' => $this->peopleList(),
                'change.note' => $this->changeNote($payload),
                'change.rename' => $this->changeRename($payload),
                'change.text_fix' => $this->changeTextFix($payload),
                'change.page_edit' => $this->changePageEdit($payload),
                'change.schedule' => $this->changeSchedule($payload),
                'change.undo_since' => $this->changeUndoSince($payload),
                'change.hand_over' => $this->changeHandOver($payload),
                'change.edit_file' => $this->changeEditFile($payload),
                'change.from_patch' => $this->changeFromPatch($payload),
                'change.link' => $this->changeLink($payload),
                'change.picture' => $this->changePicture($payload),
                'change.look' => $this->changeLook($payload),
                'site.colours' => $this->siteColours(),
                'todo.list' => $this->todoList($payload),
                'todo.add' => $this->todoAdd($payload),
                'todo.update' => $this->todoUpdate($payload),
                'todo.delete' => $this->todoDelete($payload),
                'change.part' => $this->changePart($payload),
                'part.find' => $this->partFind($payload),
                'site.fonts' => $this->siteFonts(),
                'site.pages' => $this->sitePages(),
                'site.pictures' => $this->sitePictures($payload),
                'job.start' => $this->jobStart($payload),
                'job.update' => $this->jobUpdate($payload),
                'plan.take' => $this->planTake($payload),
                'plan.show' => $this->planShow($payload),
                'plan.run' => $this->planRun($payload),
                'plan.stop' => $this->planStop($payload),
                'plan.publish' => $this->planPublish($payload),
                'plan.undo' => $this->planUndo($payload),
                'offer.list' => $this->offerList(),
                'offer.plan' => $this->offerPlan($payload),
                'change.pull' => $this->changePull($payload),
                'point.list' => $this->pointList($payload),
                'point.add' => $this->pointAdd($payload),
                'point.delete' => $this->pointDelete($payload),
                'point.restore' => $this->pointRestore($payload),
                'share.create' => $this->shareCreate($payload),
                'share.revoke' => $this->shareRevoke($payload),
                'share.list' => $this->shareList($payload),
                // A share link's two verbs take no session: the link's secret is the permission.
                'share.view' => $this->shareView($payload),
                'share.answer' => $this->shareAnswer($payload),
                'change.report' => $this->changeReport($payload),
                'site.attention' => $this->siteAttention($payload),
                'site.profile' => $this->siteProfile($payload),
                'site.watch' => ['state' => $this->runWatch(true)],
                'mcp.call' => $this->mcpCall($payload),
                'mcp.keys' => $this->mcpKeys($payload),
                'mcp.key_add' => $this->mcpKeyAdd($payload),
                'mcp.key_remove' => $this->mcpKeyRemove($payload),
                'improve.list' => $this->improveList($payload),
                'improve.start' => $this->improveStart($payload),
                'improve.show' => $this->improveShow($payload),
                'improve.stop' => $this->improveStop($payload),
                'improve.mark' => $this->improveMark($payload),
                'improve.monthly' => $this->improveMonthlySet($payload),
                'improve.picture' => $this->improvePicture($payload),
                'profile.save' => $this->profileSave($payload),
                'proof.show' => $this->proofShow($payload),
                'proof.start' => $this->proofStart($payload),
                'proof.picture' => $this->proofPicture($payload),
                default => throw new RuntimeException('Unhandled verb: ' . $verb),
            };

            return ['ok' => true, 'data' => $data, 'error' => ''];
        } catch (ConflictException $e) {
            // A conflict is an expected outcome, not a failure. The apply or revert was refused
            // to protect an edit made outside this tool. The paths let the UI name the files.
            return [
                'ok' => false,
                'data' => ['conflict' => true, 'paths' => $e->paths],
                'error' => $e->getMessage(),
            ];
        } catch (UserFacingException $e) {
            return ['ok' => false, 'data' => match ($e->getCode()) {
                UserFacingException::PART_WAY => ['part_way' => true],
                UserFacingException::ANOTHER_DRAFT => ['another_draft' => true],
                default => [],
            }, 'error' => $e->getMessage()];
        } catch (\Throwable $e) {
            $reference = bin2hex(random_bytes(6));
            $this->logger->error('Bridge verb failed', [
                'verb' => $verb,
                'reference' => $reference,
                'error' => $e->getMessage(),
                'file' => basename($e->getFile()) . ':' . $e->getLine(),
            ]);

            // Only a UserFacingException message reaches the browser. Any other error may
            // contain a path or a database detail, so the browser gets a reference to the log
            // line instead.
            return [
                'ok' => false,
                'data' => ['reference' => $reference],
                'error' => 'The request failed. Reference ' . $reference . ' in the server log.',
            ];
        }
    }

    /**
     * Look up the caller from the session token and put their user id into the payload,
     * replacing any user id the web tier sent. Verbs that change state also need the CSRF
     * token that belongs to that session.
     *
     * Returns the payload with `token` and `csrf` removed. When the caller must be refused it
     * returns ['__refused' => 'session' or 'csrf'] instead, which handle() turns into a reply.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function withCaller(string $verb, array $payload): array
    {
        $resolved = $this->sessions->resolve((string) ($payload['token'] ?? ''));

        if ($resolved === null) {
            return ['__refused' => 'session'];
        }

        // Reading the site's map carries no token; rebuilding it is a change and does.
        if (in_array($verb, self::CHANGES_STATE, true) || ($verb === 'site.profile' && ($payload['refresh'] ?? false) === true)) {
            $expected = (string) $resolved['session']['csrf_token'];
            $given = (string) ($payload['csrf'] ?? '');

            if ($expected === '' || !hash_equals($expected, $given)) {
                $this->logger->security('Bridge refused a request without a matching CSRF token', ['verb' => $verb]);

                return ['__refused' => 'csrf'];
            }
        }

        if (in_array($verb, self::OWNER_ONLY, true) && !(bool) $resolved['user']['is_owner']) {
            throw new UserFacingException('Only the owner of this install can do that.');
        }

        unset($payload['token'], $payload['csrf']);
        $payload['user_id'] = (int) $resolved['user']['id'];
        // The session that asked, decided here like the user id, never taken from the web tier.
        $payload['session_id'] = (int) $resolved['session']['id'];

        return $payload;
    }

    /** Who a conversation belongs to: the person who asked for its changes. */
    private function conversationOwner(int $conversationId): int
    {
        return (int) ($this->db->selectOne('SELECT user_id FROM conversations WHERE id = ?', [$conversationId])['user_id'] ?? 0);
    }

    /** A person as the drawer names them: their name, or their email address without one. */
    private function personName(int $userId): string
    {
        $row = $this->db->selectOne('SELECT display_name, email FROM users WHERE id = ?', [$userId]);

        if ($row === null) {
            return '';
        }

        return trim((string) ($row['display_name'] ?? '')) !== '' ? (string) $row['display_name'] : (string) $row['email'];
    }

    // ----------------------------------------------------------------- shared --

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function ownedConversation(array $payload): array
    {
        $id = (int) ($payload['conversation_id'] ?? 0);
        $userId = (int) ($payload['user_id'] ?? 0);

        // The ownership check is in the WHERE clause, so a row that belongs to someone else is
        // never fetched.
        $row = $this->db->selectOne(
            'SELECT * FROM conversations WHERE id = ? AND user_id = ?',
            [$id, $userId]
        );

        if ($row === null) {
            throw new UserFacingException('No such conversation.');
        }

        return $row;
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function ownedChange(array $payload): array
    {
        $id = (int) ($payload['change_id'] ?? 0);
        $userId = (int) ($payload['user_id'] ?? 0);

        $row = $this->db->selectOne(
            'SELECT c.* FROM changes c
             JOIN conversations v ON v.id = c.conversation_id
             WHERE c.id = ? AND (v.user_id = ? OR c.handed_to = ?)',
            [$id, $userId, $userId]
        );

        if ($row === null) {
            throw new UserFacingException('No such change.');
        }

        return $row;
    }

    private function stageFor(int $changeId): Stage
    {
        return new Stage(
            $this->stageRoot() . '/' . $changeId,
            $this->config->requireString('site_app_root'),
            $this->denyList(),
            $this->underFiles($changeId)
        );
    }

    private function denyList(): DenyList
    {
        return DenyList::forInstall(
            $this->adapter,
            $this->config->requireString('site_app_root'),
            $this->ownPaths()
        )->alsoUnread($this->credentialFiles());
    }

    /** @var array{int, list<string>}|null When a plain PHP site's password files were last looked for, and which they were. */
    private ?array $credentials = null;

    /**
     * A plain PHP site's files that hold a password or a key: no file name says which they are.
     * Kept for a few seconds, since a list of files asks once for each.
     *
     * @return list<string> Paths from the site's root.
     */
    private function credentialFiles(bool $again = false): array
    {
        if ($this->adapter->id() !== 'plainphp') {
            return [];
        }

        if ($again || $this->credentials === null || time() - $this->credentials[0] > 5) {
            $this->credentials = [time(), SecretScanner::credentialFiles($this->config->requireString('site_app_root'))['files']];
        }

        return $this->credentials[1];
    }

    /**
     * What a turn may not read: the file names that are always secret, and then, looked for
     * afresh, this site's own files with a password in them.
     *
     * @return list<string>
     */
    private function noRead(): array
    {
        return [...DenyList::patterns()['no_read'], ...array_map(static fn (string $file): string => '/' . $file, $this->credentialFiles(true))];
    }

    /**
     * The install's own folders and files, which the agent must not read or write.
     *
     * @return list<string>
     */
    private function ownPaths(): array
    {
        $dataDir = $this->config->requireString('data_dir');

        $home = $this->config->requireString('agent.claude_home');
        $configDir = (string) $this->config->get('agent.claude_config_dir', '');

        return array_values(array_unique(array_filter([
            $dataDir,
            // The interface's folder in the website (/webgentic): not the AI's to read or change.
            WebFolder::inSite($this->config),
            // Preview copies are made by the daemon from reviewed files; the agent never touches them.
            $this->previewRoot(),
            // The credential folder, not the whole home folder. On shared hosting the agent
            // user's home can contain the website itself.
            $configDir !== '' ? $configDir : $home . '/.claude',
            dirname($this->tokenFile()),
            dirname((string) $this->config->get('config_path', '/etc/webgentic-local/config.php')),
            dirname(__DIR__, 2),
        ])));
    }

    /** @param array<string, mixed> $user @return array<string, mixed> */
    private function publicUser(array $user): array
    {
        // The password hash never leaves the daemon. Listing the fields to return is safer than
        // unsetting the hash, because a renamed field would start leaking.
        return [
            'id' => (int) $user['id'],
            'email' => (string) $user['email'],
            'display_name' => (string) $user['display_name'],
            'source' => (string) $user['source'],
            'is_owner' => (bool) $user['is_owner'],
        ];
    }

    private function setting(string $name): string
    {
        $row = $this->db->selectOne('SELECT value FROM settings WHERE name = ?', [$name]);

        return (string) ($row['value'] ?? '');
    }

    private function audit(string $actor, string $action, string $subject, string $detail, string $ip): void
    {
        $this->db->execute(
            'INSERT INTO audit (at, actor, action, subject, detail, ip) VALUES (?, ?, ?, ?, ?, ?)',
            [$this->clock->now(), $actor, $action, $subject, Logger::scrub($detail), $ip]
        );
    }

    /**
     * Where staging copies live. It is outside the data directory so that a turn's rules can
     * deny the whole data directory and still let the turn work in its own staging copy.
     * The default is the data directory's path with `-stage` added.
     */
    private function stageRoot(): string
    {
        $configured = rtrim((string) $this->config->get('stage_root', ''), '/\\');

        return $configured !== '' ? $configured : rtrim($this->config->requireString('data_dir'), '/\\') . '-stage';
    }

    /**
     * Where the files attached to conversations live, one folder for each conversation. Like
     * the staging root it is outside the data directory, so a turn can be denied the whole data
     * directory and still read its own conversation's files. The default is the data
     * directory's path with `-files` added.
     */
    private function filesRoot(): string
    {
        $configured = rtrim((string) $this->config->get('files_root', ''), '/\\');

        return $configured !== '' ? $configured : rtrim($this->config->requireString('data_dir'), '/\\') . '-files';
    }

    /**
     * Where preview copies live: `preview_root`, or the data directory's path with `-preview`
     * added. Outside the data directory, because the site's PHP must be able to read it.
     */
    private function previewRoot(): string
    {
        $configured = rtrim((string) $this->config->get('preview_root', ''), '/\\');

        return $configured !== '' ? $configured : rtrim($this->config->requireString('data_dir'), '/\\') . '-preview';
    }

    private function preview(Stage $stage): Preview
    {
        $sitePath = (string) (parse_url((string) $this->config->get('site_url', ''), PHP_URL_PATH) ?? '');

        return new Preview(
            $this->previewRoot(),
            $stage,
            $this->adapter,
            (string) $this->config->get('site_doc_root', ''),
            rtrim($sitePath, '/')
        );
    }

    private function conversationFiles(): ConversationFiles
    {
        return new ConversationFiles($this->db, $this->clock, $this->filesRoot());
    }

    private function uploads(): UploadStore
    {
        return new UploadStore(
            $this->config->requireString('data_dir'),
            (string) $this->config->get('auth.pepper', ''),
            $this->clock,
            new FilePolicy()
        );
    }

    private function tokenFile(): string
    {
        $configured = (string) $this->config->get('agent.token_file', '');

        return $configured !== '' ? $configured : rtrim($this->config->requireString('data_dir'), '/\\') . '/claude-token/token.json';
    }

    private function secretScanner(): SecretScanner
    {
        $scanner = new SecretScanner();
        $configDir = (string) $this->config->get('agent.claude_config_dir', '');
        $credentialDir = $configDir !== '' ? $configDir : $this->config->requireString('agent.claude_home') . '/.claude';
        $scanner->addCredentialFile($credentialDir . '/.credentials.json');
        $token = $this->claudeLogin()->token();

        if ($token !== null) {
            $scanner->addForbiddenLiteral($token);
        }

        if ($this->pullToken() !== '') {
            $scanner->addForbiddenLiteral($this->pullToken());
        }

        $image = $this->imageKey();

        if ($image !== null) {
            $scanner->addForbiddenLiteral($image['key']);
        }

        return $scanner;
    }

    /** @return array<string, string> Server directories and the words shown in their place. */
    private function pathWords(): array
    {
        return [
            $this->config->requireString('site_app_root') => 'the site',
            $this->stageRoot() => 'the working copy',
            $this->config->requireString('data_dir') => 'the data directory',
        ];
    }

    public const SAVED_MAX = 30;
    public const SAVED_BODY_MAX = 4000;

    public function config(): Config
    {
        return $this->config;
    }
}
