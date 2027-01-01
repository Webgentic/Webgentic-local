<?php

declare(strict_types=1);

namespace Webgentic\Local\Http;

use Webgentic\Local\Bridge\AgentClient;
use Webgentic\Local\Bridge\BridgeException;
use Webgentic\Local\Bridge\Client;
use Webgentic\Local\Bridge\Protocol;
use Webgentic\Local\Mcp\Server;
use Webgentic\Local\Support\Config;

/**
 * The web tier: routes a request, checks the session and CSRF token, and calls the daemon.
 *
 * It holds no database handle, no credential and no state file. Everything it serves comes
 * from a call to the daemon over the bridge (the Unix socket the daemon listens on). The
 * bridge accepts a fixed list of verbs and none of them takes a path or filename, so someone
 * who compromises the web tier can only call those verbs as a user they can authenticate as.
 * See SECURITY.md.
 *
 * tests/Arch/ArchitectureTest.php checks that nothing under src/Http/ mentions the storage
 * classes.
 */
final class Kernel
{
    private const BINDING_COOKIE = 'wgl_cms_binding';

    /** The largest MCP request the web tier passes on (a bridge frame is at most 4 MiB). */
    private const MCP_BODY_MAX = 1572864;

    /** How much of a request body to read: one byte over an address's limit, so the limit can be told. */
    public static function bodyLimit(string $requestUri): int
    {
        // Nothing but /mcp is larger than 1 MiB, and an unbounded read could exhaust memory.
        return str_ends_with((string) parse_url($requestUri, PHP_URL_PATH), '/mcp') ? self::MCP_BODY_MAX + 1 : 1048576;
    }

    /** The most a decoded MCP request may take once the bridge encodes it again. */
    private const MCP_FRAME_MAX = 3145728;

    private Router $router;

    public function __construct(
        private Config $config,
        private Client $bridge
    ) {
        $this->router = new Router();
    }

    public function router(): Router
    {
        return $this->router;
    }

    public function handle(Request $request): Response
    {
        try {
            $response = $this->route($request);
        } catch (\Throwable $e) {
            // Nothing leaves as PHP's own bare 500, without our headers.
            $response = $this->failed($e);
        }

        foreach (SecurityHeaders::all($request->secure, $this->frameAncestors()) as $name => $value) {
            if (!isset($response->headers[$name])) {
                $response = $response->withHeader($name, $value);
            }
        }

        return $response;
    }

    /**
     * The origins that may show the interface in a frame: the website's own address and its
     * www. twin, plus any listed in dock.extra_origins. Nothing when the drawer is switched off
     * or the website's address is unknown.
     *
     * @return list<string>
     */
    public function frameAncestors(): array
    {
        if ($this->config->get('dock.enabled', true) === false) {
            return [];
        }

        $origins = [];
        $site = parse_url((string) $this->config->get('site_url', ''));

        if (is_array($site) && isset($site['scheme'], $site['host'])) {
            $port = isset($site['port']) ? ':' . $site['port'] : '';
            $host = strtolower((string) $site['host']);
            $twin = str_starts_with($host, 'www.') ? substr($host, 4) : 'www.' . $host;
            $origins[] = $site['scheme'] . '://' . $host . $port;

            // An IP address or a single-label host has no www. twin.
            if (!filter_var($host, FILTER_VALIDATE_IP) && str_contains($host, '.')) {
                $origins[] = $site['scheme'] . '://' . $twin . $port;
            }
        }

        foreach ((array) $this->config->get('dock.extra_origins', []) as $extra) {
            $origins[] = (string) $extra;
        }

        if ($origins === []) {
            return [];
        }

        // The interface may always frame itself: on an install that shares the website's
        // hostname (base_path mode) the drawer and the page are one origin.
        $clean = SecurityHeaders::ancestors($origins);

        return $clean === [] ? [] : ["'self'", ...$clean];
    }

    private function route(Request $request): Response
    {
        $matched = $this->router->match($request->method, $request->path);

        // An unknown path gets a bare 404. A 405 or 403 would confirm that the path exists.
        if ($matched === null) {
            return Response::notFound();
        }

        $route = $matched['route'];
        $params = $matched['params'];

        try {
            $state = $this->claimState();
        } catch (BridgeException $e) {
            return $this->bridgeDown($e, $request);
        }

        $claimed = (bool) ($state['claimed'] ?? false);

        // The claim route disappears once the install is claimed. It answers 404, not 403.
        if ($route['auth'] === Router::AUTH_PRECLAIM && $claimed) {
            return Response::notFound();
        }

        // Until the install is claimed there are no accounts, so every route that needs a
        // session (and password sign-in) answers 404.
        if (
            !$claimed
            && in_array($route['auth'], [Router::AUTH_REQUIRED, Router::AUTH_KEY], true)
        ) {
            return Response::notFound();
        }

        if (!$claimed && $route['handler'] === 'login') {
            return Response::notFound();
        }

        // Another website must not sign this browser in to an account its sender knows.
        if (in_array($route['handler'], ['claim', 'login'], true) && Csrf::fromElsewhere($request, $this->allowedOrigins())) {
            return Response::json([
                'error' => 'csrf',
                'message' => 'This came from another address, which is not this install. Open the interface at its own address.',
            ], 403);
        }

        $session = null;

        if ($route['auth'] === Router::AUTH_REQUIRED) {
            try {
                $session = $this->resolveSession($request);
            } catch (BridgeException $e) {
                return $this->bridgeDown($e, $request);
            }

            if ($session === null) {
                return Response::unauthenticated();
            }

            if ($route['csrf']) {
                $error = Csrf::check($request, (string) $session['csrf'], $this->allowedOrigins());

                if ($error !== null) {
                    return Response::json(['error' => 'csrf', 'message' => $error], 403);
                }
            }
        }

        try {
            return $this->dispatch($route['handler'], $request, $params, $session, $state);
        } catch (BridgeException $e) {
            return $this->bridgeDown($e, $request, (bool) ($session['user']['is_owner'] ?? false));
        } catch (\Throwable $e) {
            return $this->failed($e);
        }
    }

    /** The ordinary error page: what went wrong goes to the log, a reference to the person. */
    private function failed(\Throwable $e): Response
    {
        $reference = bin2hex(random_bytes(6));
        error_log('[webgentic-local] ' . $reference . ' ' . $e->getMessage());

        return Response::serverError($reference);
    }

    /**
     * @param array<string, string>     $params
     * @param array<string, mixed>|null $session
     * @param array<string, mixed>      $state
     */
    private function dispatch(
        string $handler,
        Request $request,
        array $params,
        ?array $session,
        array $state
    ): Response {
        // The daemon decides who is asking, from the session token. The web tier passes on
        // what the browser sent: the session cookie and the CSRF header.
        $auth = [
            'token' => $request->cookie($this->cookieName()),
            'csrf' => $request->header(Csrf::HEADER),
        ];

        return match ($handler) {
            'index' => $this->index($request, $session, $state),
            'claim' => $this->claim($request),
            'login' => $this->login($request),
            'cmsStart' => $this->cmsStart($request),
            'cmsCallback' => $this->cmsCallback($request),
            'logout' => $this->logout($request),

            'me' => Response::json([
                'user' => $session['user'] ?? [],
                'csrf' => $session['csrf'] ?? '',
                'cms' => $state['cms_label'] ?? '',
            ]),

            'listConversations' => Response::json(
                $this->bridge->call('conversation.list', $auth)
            ),
            'createConversation' => Response::json(
                $this->bridge->call('conversation.create', [
                    ...$auth,
                    'title' => $request->input('title'),
                ]),
                201
            ),
            'showConversation' => Response::json(
                $this->bridge->call('conversation.show', [
                    ...$auth,
                    'conversation_id' => (int) $params['id'],
                ])
            ),

            'startTurn' => Response::json($this->bridge->call('turn.start', [
                ...$auth,
                'conversation_id' => $request->intInput('conversation_id'),
                'phase' => $request->input('phase', 'plan'),
                'prompt' => $request->input('prompt'),
                'plan' => $request->input('plan'),
                // The short name the agent gave the change with its plan. Cleaned by the daemon.
                'title' => $request->input('title'),
                'files' => $this->stringList($request->json['files'] ?? null),
                // A waiting change this edit builds on ("Ask for a change" in a review).
                'revise_of' => $request->intInput('revise_of'),
                // The step of a larger job this turn plans or makes.
                'step_id' => $request->intInput('step_id'),
                // Upload ids from the pieces already sent. The daemon checks each one.
                'attachments' => $this->stringList($request->json['attachments'] ?? null),
                // Where the person was, from the drawer on the website's pages. The daemon
                // cleans and caps it; it only ever becomes a hint in the agent's instructions.
                'context' => is_array($request->json['context'] ?? null) ? $request->json['context'] : null,
            ])),
            'uploadBegin' => $this->uploadBegin($request, $auth),
            'uploadPiece' => $this->uploadPiece($request, $auth, (string) $params['id']),
            'uploadDiscard' => Response::json($this->bridge->call('upload.discard', [
                ...$auth,
                'upload_id' => (string) $params['id'],
            ])),
            'attachmentPreview' => $this->attachmentPreview($auth, (string) $params['id']),
            'turnEvents' => Response::json($this->bridge->call('turn.events', [
                ...$auth,
                'turn_id' => (int) $params['id'],
                'offset' => $request->intInput('offset'),
            ])),
            'interruptTurn' => Response::json($this->bridge->call('turn.interrupt', [
                ...$auth,
                'turn_id' => (int) $params['id'],
            ])),

            'changePatch' => $this->changePatch($auth, (int) $params['id'], substr($request->input('path'), 0, 1000)),
            'changeFile' => $this->changeFile(
                $auth,
                (int) $params['id'],
                substr($request->input('path'), 0, 1000),
                $request->input('version') === 'before' ? 'before' : 'after'
            ),
            'showSettings' => Response::json($this->bridge->call('settings.show', $auth)),
            'saveSettings' => Response::json($this->bridge->call('settings.save', [
                ...$auth,
                'model' => is_string($request->json['model'] ?? null) ? $request->json['model'] : null,
                'notes' => is_string($request->json['notes'] ?? null) ? $request->json['notes'] : null,
                'check_paths' => is_string($request->json['check_paths'] ?? null) ? $request->json['check_paths'] : null,
                'publish_paused' => is_bool($request->json['publish_paused'] ?? null) ? $request->json['publish_paused'] : null,
                'pause_reason' => is_string($request->json['pause_reason'] ?? null) ? $request->json['pause_reason'] : null,
                'daily_limit' => is_int($request->json['daily_limit'] ?? null) || is_string($request->json['daily_limit'] ?? null)
                    ? $request->json['daily_limit'] : null,
                'default_view' => is_string($request->json['default_view'] ?? null) ? $request->json['default_view'] : null,
                'house_words' => is_string($request->json['house_words'] ?? null) ? $request->json['house_words'] : null,
                'watch' => is_bool($request->json['watch'] ?? null) ? $request->json['watch'] : null,
                'site_map' => is_bool($request->json['site_map'] ?? null) ? $request->json['site_map'] : null,
                'proof' => is_bool($request->json['proof'] ?? null) ? $request->json['proof'] : null,
                'ip' => $request->ip,
            ])),
            'clearCache' => Response::json($this->bridge->call('site.clear_cache', [
                ...$auth,
                'ip' => $request->ip,
            ])),
            'cacheState' => Response::json($this->bridge->call('site.cache_state', $auth)),
            'siteHealth' => Response::json($this->bridge->call('site.health', $auth)),
            'siteDiagnostics' => $this->download($this->bridge->call('site.diagnostics', $auth), 'json'),
            'endOtherSessions' => Response::json($this->bridge->call('session.end_others', [
                ...$auth,
                'ip' => $request->ip,
            ])),
            'makeImage' => Response::json($this->bridge->call('image.make', [
                ...$auth,
                'words' => $request->input('words'),
                'shape' => $request->input('shape'),
                'ip' => $request->ip,
            ]), 201),
            'lookImage' => Response::json($this->bridge->call('image.look', [
                ...$auth,
                'image_id' => (int) $params['id'],
            ])),
            'listSaved' => Response::json($this->bridge->call('saved.list', $auth)),
            'saveSaved' => Response::json($this->bridge->call('saved.save', [
                ...$auth,
                'title' => $request->input('title'),
                'body' => $request->input('body'),
            ])),
            'deleteSaved' => Response::json($this->bridge->call('saved.delete', [
                ...$auth,
                'saved_id' => (int) $params['id'],
            ])),
            'updateSaved' => Response::json($this->bridge->call('saved.update', [
                ...$auth,
                'saved_id' => (int) $params['id'],
                'body' => $request->input('body'),
            ])),
            'updateConversation' => Response::json($this->bridge->call('conversation.update', [
                ...$auth,
                'conversation_id' => (int) $params['id'],
                'title' => is_string($request->json['title'] ?? null) ? $request->json['title'] : null,
                'pinned' => is_bool($request->json['pinned'] ?? null) ? $request->json['pinned'] : null,
                'archived' => is_bool($request->json['archived'] ?? null) ? $request->json['archived'] : null,
            ])),
            'usageSummary' => Response::json($this->bridge->call('usage.summary', $auth)),
            'listPeople' => Response::json($this->bridge->call('people.list', $auth)),
            'textFix' => Response::json($this->bridge->call('change.text_fix', [
                ...$auth,
                'conversation_id' => (int) ($request->json['conversation_id'] ?? 0),
                'find' => is_string($request->json['find'] ?? null) ? $request->json['find'] : '',
                'replace' => is_string($request->json['replace'] ?? null) ? $request->json['replace'] : '',
                // "all", or one place the drawer listed: {path, n}.
                'place' => self::textFixPlace($request->json['place'] ?? null),
                // An old copyright year: nothing is made unless it is the one visitors read.
                'certain' => ($request->json['certain'] ?? false) === true,
                'context' => is_array($request->json['context'] ?? null) ? $request->json['context'] : null,
                'ip' => $request->ip,
            ])),
            'pageEdit' => Response::json($this->bridge->call('change.page_edit', [
                ...$auth,
                'conversation_id' => (int) ($request->json['conversation_id'] ?? 0),
                'edits' => is_array($request->json['edits'] ?? null) ? array_values(array_slice($request->json['edits'], 0, 30)) : [],
                'context' => is_array($request->json['context'] ?? null) ? $request->json['context'] : null,
                'ip' => $request->ip,
            ])),
            'noteChange' => Response::json($this->bridge->call('change.note', [
                ...$auth,
                'change_id' => (int) $params['id'],
                'note' => is_string($request->json['note'] ?? null) ? $request->json['note'] : null,
            ])),
            'renameChange' => Response::json($this->bridge->call('change.rename', [
                ...$auth,
                'change_id' => (int) $params['id'],
                'title' => is_string($request->json['title'] ?? null) ? $request->json['title'] : '',
            ])),
            'undoCheck' => Response::json($this->bridge->call('change.undo_check', [
                ...$auth,
                'change_id' => (int) $params['id'],
            ])),
            'changeReceipt' => $this->download($this->bridge->call('change.receipt', [
                ...$auth,
                'change_id' => (int) $params['id'],
            ]), 'receipt'),
            'exportConversation' => $this->download($this->bridge->call('conversation.export', [
                ...$auth,
                'conversation_id' => (int) $params['id'],
            ]), 'md'),
            'restoreChange' => Response::json($this->bridge->call('change.restore', [
                ...$auth,
                'change_id' => (int) $params['id'],
                'ip' => $request->ip,
            ])),
            'pathCheck' => Response::json($this->bridge->call('site.path_check', [
                ...$auth,
                'path' => $request->input('path'),
            ])),
            'listChanges' => Response::json($this->bridge->call('change.list', $auth)),
            'changeLog' => $this->download($this->bridge->call('change.log', [
                ...$auth,
                'ids' => substr($request->input('ids'), 0, 4000),
                'format' => $request->input('format') === 'json' ? 'json' : 'csv',
            ]), $request->input('format') === 'json' ? 'changes-json' : 'csv'),
            'showChange' => Response::json($this->bridge->call('change.show', [
                ...$auth,
                'change_id' => (int) $params['id'],
            ])),
            'previewChange' => Response::json($this->bridge->call('change.preview', [
                ...$auth,
                'change_id' => (int) $params['id'],
            ])),
            'approveChange' => Response::json($this->bridge->call('change.approve', [
                ...$auth,
                'change_id' => (int) $params['id'],
                // The files to publish when the reviewer leaves some out; empty means all.
                'files' => $this->stringList($request->json['files'] ?? null),
                // The reviewer ticked "I have read all of this change" on a large change.
                'confirm_large' => ($request->json['confirm_large'] ?? false) === true,
                // What the reviewer said yes to, by its kind: see Seo\AskFirst.
                'yes' => $this->stringList($request->json['yes'] ?? null),
                'print' => (string) $request->input('print'),
                // "Try it live": undo it by itself after this many seconds unless kept.
                'undo_after' => is_int($request->json['undo_after'] ?? null) ? $request->json['undo_after'] : null,
                'ip' => $request->ip,
            ])),
            'rejectChange' => Response::json($this->bridge->call('change.reject', [
                ...$auth,
                'change_id' => (int) $params['id'],
                'ip' => $request->ip,
            ])),
            'revertChange' => Response::json($this->bridge->call('change.revert', [
                ...$auth,
                'change_id' => (int) $params['id'],
                'ip' => $request->ip,
            ])),

            'scheduleChange' => Response::json($this->bridge->call('change.schedule', [
                ...$auth,
                'change_id' => (int) $params['id'],
                'what' => $request->input('what') === 'undo' ? 'undo' : 'publish',
                // A Unix time, or null to clear it.
                'at' => is_int($request->json['at'] ?? null) ? $request->json['at'] : null,
                'files' => $this->stringList($request->json['files'] ?? null),
                'confirm_large' => ($request->json['confirm_large'] ?? false) === true,
                'yes' => $this->stringList($request->json['yes'] ?? null),
                'print' => (string) $request->input('print'),
                'ip' => $request->ip,
            ])),
            'undoSince' => Response::json($this->bridge->call('change.undo_since', [
                ...$auth,
                'change_id' => (int) $params['id'],
                'dry_run' => ($request->json['dry_run'] ?? false) === true,
                // As it came, whatever it is: a list that is wrong is refused there, never left out.
                ...(array_key_exists('together', $request->json) ? ['together' => $request->json['together']] : []),
                'ip' => $request->ip,
            ])),
            'handOver' => Response::json($this->bridge->call('change.hand_over', [
                ...$auth,
                'change_id' => (int) $params['id'],
                'back' => ($request->json['back'] ?? false) === true,
                'ip' => $request->ip,
            ])),
            'describePicture' => Response::json($this->bridge->call('change.describe', [
                ...$auth,
                'change_id' => (int) $params['id'],
                'path' => substr($request->input('path'), 0, 1000),
                'src' => substr($request->input('src'), 0, 2000),
                'was' => is_string($request->json['was'] ?? null) ? $request->json['was'] : null,
                'alt' => substr($request->input('alt'), 0, 2000),
                'ip' => $request->ip,
            ])),
            'editFile' => Response::json($this->bridge->call('change.edit_file', [
                ...$auth,
                'change_id' => (int) $params['id'],
                'path' => substr($request->input('path'), 0, 1000),
                'content' => is_string($request->json['content'] ?? null) ? $request->json['content'] : null,
                'ip' => $request->ip,
            ])),
            'fromPatch' => Response::json($this->bridge->call('change.from_patch', [
                ...$auth,
                'conversation_id' => (int) ($request->json['conversation_id'] ?? 0),
                'patch' => is_string($request->json['patch'] ?? null) ? $request->json['patch'] : '',
                'name' => mb_strcut($request->input('name'), 0, 200, 'UTF-8'),
                'context' => is_array($request->json['context'] ?? null) ? $request->json['context'] : null,
                'ip' => $request->ip,
            ])),
            'changeLink' => Response::json($this->bridge->call('change.link', [
                ...$auth,
                'conversation_id' => (int) ($request->json['conversation_id'] ?? 0),
                'href' => mb_strcut($request->input('href'), 0, 4000, 'UTF-8'),
                'words' => mb_strcut($request->input('words'), 0, 2000, 'UTF-8'),
                'to' => mb_strcut($request->input('to'), 0, 4000, 'UTF-8'),
                'place' => self::textFixPlace($request->json['place'] ?? null),
                'context' => is_array($request->json['context'] ?? null) ? $request->json['context'] : null,
                'ip' => $request->ip,
            ])),
            'changePicture' => Response::json($this->bridge->call('change.picture', [
                ...$auth,
                'conversation_id' => (int) ($request->json['conversation_id'] ?? 0),
                'src' => mb_strcut($request->input('src'), 0, 4000, 'UTF-8'),
                'upload_id' => substr($request->input('upload_id'), 0, 100),
                'media_id' => $request->intInput('media_id'),
                'alt' => is_string($request->json['alt'] ?? null) ? mb_strcut($request->json['alt'], 0, 2000, 'UTF-8') : null,
                'place' => self::textFixPlace($request->json['place'] ?? null),
                'context' => is_array($request->json['context'] ?? null) ? $request->json['context'] : null,
                'ip' => $request->ip,
            ])),
            'changeLook' => Response::json($this->bridge->call('change.look', [
                ...$auth,
                'conversation_id' => (int) ($request->json['conversation_id'] ?? 0),
                'selector' => substr($request->input('selector'), 0, 700),
                'sheets' => array_slice(array_values(array_filter((array) ($request->json['sheets'] ?? []), 'is_string')), 0, 40),
                'styles' => is_array($request->json['styles'] ?? null) ? $request->json['styles'] : [],
                'was' => is_array($request->json['was'] ?? null) ? $request->json['was'] : [],
                'hide' => substr($request->input('hide'), 0, 20),
                'words' => mb_strcut($request->input('words'), 0, 2000, 'UTF-8'),
                'context' => is_array($request->json['context'] ?? null) ? $request->json['context'] : null,
                'ip' => $request->ip,
            ])),
            'siteColours' => Response::json($this->bridge->call('site.colours', $auth)),
            'jobStart' => Response::json($this->bridge->call('job.start', [
                ...$auth,
                'conversation_id' => $request->intInput('conversation_id'),
                'title' => mb_strcut($request->input('title'), 0, 400, 'UTF-8'),
                'request' => mb_strcut($request->input('request'), 0, 8000, 'UTF-8'),
                // Blank ones stay in their place: left_out counts positions in the list as it was sent.
                'steps' => array_slice(array_map(
                    static fn (mixed $step): string => is_string($step) ? trim($step) : '',
                    is_array($request->json['steps'] ?? null) ? array_values($request->json['steps']) : []
                ), 0, 20),
                'pages' => array_map(
                    static fn (mixed $page): string => is_string($page) ? $page : '',
                    is_array($request->json['pages'] ?? null) ? array_slice(array_values($request->json['pages']), 0, 20) : []
                ),
                // null is "the step before". Anything else that is not a position becomes -1: refused.
                'after' => array_map(
                    static fn (mixed $position): ?int => is_int($position) || $position === null ? $position : -1,
                    is_array($request->json['after'] ?? []) ? array_slice(array_values($request->json['after'] ?? []), 0, 21) : [-1]
                ),
                // Anything that is not a position becomes 0, which no list has: refused, not ignored.
                'left_out' => array_map(
                    static fn (mixed $position): int => is_int($position) ? $position : 0,
                    is_array($request->json['left_out'] ?? []) ? array_values($request->json['left_out'] ?? []) : [0]
                ),
                'known_job' => $request->intInput('known_job'),
            ])),
            'jobUpdate' => Response::json($this->bridge->call('job.update', [
                ...$auth,
                'job_id' => (int) $params['id'],
                'do' => substr($request->input('do'), 0, 10),
                'step_id' => $request->intInput('step_id'),
                'change_id' => $request->intInput('change_id'),
            ])),
            'offerList' => Response::json($this->bridge->call('offer.list', $auth)),
            'offerPlan' => Response::json($this->bridge->call('offer.plan', [
                ...$auth,
                'conversation_id' => $request->intInput('conversation_id'),
                'request' => $request->input('request'),
                'offer' => ($request->json['offer'] ?? false) === true,
                'only' => $request->input('only'),
            ])),
            'planShow' => Response::json($this->bridge->call('plan.show', [
                ...$auth,
                'plan_id' => (int) $params['id'],
                'group_id' => max(0, (int) (is_string($request->query['group'] ?? null) ? $request->query['group'] : 0)),
            ])),
            'planAct' => $this->planAct($request, $auth, (int) $params['id']),
            'changePull' => Response::json($this->bridge->call('change.pull', [
                ...$auth,
                'change_id' => (int) $params['id'],
                'do' => substr($request->input('do'), 0, 10),
                'ip' => $request->ip,
            ])),
            'sitePages' => Response::json($this->bridge->call('site.pages', $auth)),
            'sitePictures' => Response::json($this->bridge->call('site.pictures', [
                ...$auth,
                'word' => mb_strcut((string) ($request->query['word'] ?? ''), 0, 400, 'UTF-8'),
                'from' => (int) ($request->query['from'] ?? 0),
            ])),
            'todoList' => Response::json($this->bridge->call('todo.list', $auth)),
            'todoAdd' => Response::json($this->bridge->call('todo.add', [
                ...$auth,
                'jobs' => array_slice(array_values(array_filter((array) ($request->json['jobs'] ?? []), 'is_string')), 0, 60),
                'page' => mb_strcut($request->input('page'), 0, 500, 'UTF-8'),
                'spot' => substr($request->input('spot'), 0, 700),
                'spot_words' => mb_strcut($request->input('spot_words'), 0, 500, 'UTF-8'),
            ])),
            'todoUpdate' => Response::json($this->bridge->call('todo.update', [
                ...$auth,
                'todo_id' => (int) $params['id'],
                'done' => is_bool($request->json['done'] ?? null) ? $request->json['done'] : null,
                'body' => is_string($request->json['body'] ?? null) ? $request->json['body'] : null,
            ])),
            'todoDelete' => Response::json($this->bridge->call('todo.delete', [
                ...$auth,
                'todo_id' => (int) $params['id'],
            ])),
            'changePart' => Response::json($this->bridge->call('change.part', [
                ...$auth,
                'conversation_id' => (int) ($request->json['conversation_id'] ?? 0),
                ...self::partOf($request),
                'action' => substr($request->input('action'), 0, 20),
                'by' => is_int($request->json['by'] ?? null) ? $request->json['by'] : 0,
                // Words that stay are null: their place in the list counts.
                'texts' => array_map(
                    static fn (mixed $one): ?string => is_string($one) ? $one : null,
                    array_slice(array_values((array) ($request->json['texts'] ?? [])), 0, 60)
                ),
                'earlier' => self::besidePart($request->json['earlier'] ?? null),
                'later' => self::besidePart($request->json['later'] ?? null),
                'links' => array_slice(array_values(array_filter((array) ($request->json['links'] ?? []), 'is_string')), 0, 20),
                'place' => self::textFixPlace($request->json['place'] ?? null),
                'context' => is_array($request->json['context'] ?? null) ? $request->json['context'] : null,
                'ip' => $request->ip,
            ])),
            'findPart' => Response::json($this->bridge->call('part.find', [...$auth, ...self::partOf($request)])),
            'siteFonts' => Response::json($this->bridge->call('site.fonts', $auth)),
            'pointList' => Response::json($this->bridge->call('point.list', $auth)),
            'pointAdd' => Response::json($this->bridge->call('point.add', [
                ...$auth,
                'title' => mb_strcut($request->input('title'), 0, 1000, 'UTF-8'),
                'ip' => $request->ip,
            ])),
            'pointDelete' => Response::json($this->bridge->call('point.delete', [...$auth, 'point_id' => (int) $params['id']])),
            'pointRestore' => Response::json($this->bridge->call('point.restore', [
                ...$auth,
                'point_id' => (int) $params['id'],
                'dry_run' => ($request->json['dry_run'] ?? false) === true,
                'ip' => $request->ip,
            ])),
            'listShares' => Response::json($this->bridge->call('share.list', [...$auth, 'change_id' => (int) $params['id']])),
            'createShare' => Response::json($this->bridge->call('share.create', [
                ...$auth,
                'change_id' => (int) $params['id'],
                'days' => $request->intInput('days', 14),
                'ip' => $request->ip,
            ])),
            'revokeShare' => Response::json($this->bridge->call('share.revoke', [
                ...$auth,
                'change_id' => (int) $params['id'],
                'share_id' => (int) $params['share'],
                'ip' => $request->ip,
            ])),
            'changeReport' => $this->report($this->bridge->call('change.report', [...$auth, 'month' => substr($request->input('month'), 0, 7)])),
            'siteAttention' => Response::json($this->bridge->call('site.attention', $auth)),
            'siteProfile' => Response::json($this->bridge->call('site.profile', $auth)),
            'refreshSiteProfile' => Response::json($this->bridge->call('site.profile', [...$auth, 'refresh' => true])),
            'watchNow' => Response::json($this->bridge->call('site.watch', $auth)),
            'improveList' => Response::json($this->bridge->call('improve.list', $auth)),
            'improveStart' => Response::json($this->bridge->call('improve.start', [
                ...$auth,
                'skill' => substr($request->input('skill'), 0, 40),
                'page' => substr($request->input('page'), 0, 2000),
                'ip' => $request->ip,
            ])),
            'improveMonthly' => Response::json($this->bridge->call('improve.monthly', [
                ...$auth,
                'skill' => substr($request->input('skill'), 0, 40),
                'on' => ($request->json['on'] ?? null) === true,
            ])),
            'profileSave' => Response::json($this->bridge->call('profile.save', [
                ...$auth,
                'field' => substr($request->input('field'), 0, 40),
                'text' => mb_substr($request->input('text'), 0, 4000),
                'auto' => is_bool($request->json['auto'] ?? null) ? $request->json['auto'] : null,
            ])),
            'improveShow' => Response::json($this->bridge->call('improve.show', [...$auth, 'run_id' => (int) $params['id']])),
            'improvePicture' => self::picture($this->bridge->call('improve.picture', [
                ...$auth,
                'run_id' => (int) $params['id'],
                'name' => substr($request->input('name'), 0, 80),
            ])),
            'improveStop' => Response::json($this->bridge->call('improve.stop', [...$auth, 'run_id' => (int) $params['id']])),
            'improveMark' => Response::json($this->bridge->call('improve.mark', [
                ...$auth,
                'run_id' => (int) $params['id'],
                'findings' => $this->stringList($request->json['findings'] ?? null),
                'state' => substr($request->input('state'), 0, 20),
                'conversation_id' => (int) ($request->json['conversation_id'] ?? 0),
            ])),
            'proofShow' => Response::json($this->bridge->call('proof.show', [...$auth, 'change_id' => (int) $params['id']])),
            'proofStart' => Response::json($this->bridge->call('proof.start', [...$auth, 'change_id' => (int) $params['id']])),
            'proofPicture' => self::picture($this->bridge->call('proof.picture', [
                ...$auth,
                'change_id' => (int) $params['id'],
                'proof_id' => (int) $params['proof'],
                'name' => substr($request->input('name'), 0, 80),
            ])),
            'shareView' => $this->sharePage($request, (string) $params['token']),
            'shareAnswer' => $this->shareAnswer($request, (string) $params['token']),

            'health' => Response::json($this->bridge->call('health')),

            'claudeStatus' => Response::json($this->bridge->call('claude.status', $auth)),
            'claudeLoginStart' => Response::json($this->bridge->call('claude.login_start', $auth)),
            'claudeLoginFinish' => Response::json($this->bridge->call('claude.login_finish', [
                ...$auth,
                'code' => $request->input('code'),
            ])),
            'claudeLoginCancel' => Response::json($this->bridge->call('claude.login_cancel', $auth)),
            'claudeLogout' => Response::json($this->bridge->call('claude.logout', $auth)),

            'mcp' => $this->mcp($request),
            'mcpStream' => Response::json(['error' => 'method_not_allowed', 'message' => 'POST MCP messages here. This server offers no event stream.'], 405, ['Allow' => 'POST']),
            'mcpKeys' => Response::json($this->bridge->call('mcp.keys', $auth)),
            'mcpKeyAdd' => Response::json($this->bridge->call('mcp.key_add', [
                ...$auth,
                'name' => mb_strcut($request->input('name'), 0, 400, 'UTF-8'),
                'can' => $request->input('can') === 'propose' ? 'propose' : 'read',
                'ip' => $request->ip,
            ]), 201),
            'mcpKeyRemove' => Response::json($this->bridge->call('mcp.key_remove', [
                ...$auth,
                'key_id' => (int) $params['id'],
                'ip' => $request->ip,
            ])),

            default => Response::notFound(),
        };
    }

    // ---------------------------------------------------------------- handlers --

    /**
     * One MCP request from an AI app: JSON-RPC in the body, a key in the Authorization header.
     *
     * The web tier checks only what it can see without the database: the size, that the body
     * is JSON, and the Origin (a web page in a browser must not reach this, the MCP rule against
     * DNS rebinding). The daemon checks the key and does the work.
     */
    private function mcp(Request $request): Response
    {
        $origin = $request->header('origin');

        if ($origin !== '' && !in_array(rtrim($origin, '/'), $this->allowedOrigins(), true)) {
            return Response::json(['error' => 'forbidden', 'message' => 'Requests from web pages are refused.'], 403);
        }

        if (strlen($request->body) > self::MCP_BODY_MAX) {
            return Response::json(Server::error(null, Server::INVALID_REQUEST, 'The request is too big: 1.5 MB at most.'), 413);
        }

        // 32 levels is far more than any MCP message needs, and well under the bridge's own limit.
        $message = json_decode($request->body, true, 32);

        if (!is_array($message)) {
            return Response::json(Server::error(null, Server::PARSE_ERROR, 'The body is not JSON.'), 400);
        }

        $key = '';

        // The bridge writes non-ASCII as \u escapes, so a body under the limit can triple on the
        // way: measure it as the bridge will send it, and stay well under its 4 MiB frame.
        if (strlen(json_encode($message, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR)) > self::MCP_FRAME_MAX) {
            return Response::json(Server::error(null, Server::INVALID_REQUEST, 'The request is too big once encoded. Send less at once.'), 413);
        }

        if (preg_match('/^Bearer\s+(\S{1,200})$/i', trim($request->header('authorization')), $match) === 1) {
            $key = $match[1];
        }

        $unauthenticated = ['WWW-Authenticate' => 'Bearer realm="Webgentic Local"', 'Cache-Control' => 'no-store'];

        if ($key === '') {
            return Response::json(Server::error(null, -32001, 'Send your key as "Authorization: Bearer <key>". '
                . 'Make one in Webgentic: Settings, Sign-ins and AI apps, "Connect an AI app".'), 401, $unauthenticated);
        }

        $answer = $this->bridge->call('mcp.call', ['key' => $key, 'message' => $message, 'ip' => $request->ip]);
        $status = (int) ($answer['status'] ?? 500);
        // The reply comes as JSON text made by the daemon (McpTools::mcpCall), so an empty
        // object stays {} and is never turned into [] on the way.
        $json = $answer['json'] ?? null;

        if ($status === 404) {
            return Response::notFound();
        }

        if (!is_string($json) || $json === '') {
            return new Response($status === 202 ? 202 : 500, '', ['Cache-Control' => 'no-store']);
        }

        $headers = ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'];

        if ($status === 401) {
            $headers += $unauthenticated;
        }

        if ($status === 429) {
            $headers['Retry-After'] = (string) (int) ($answer['retry_after'] ?? 900);
        }

        return new Response($status, $json, $headers);
    }

    /**
     * @param array<string, mixed>|null $session
     * @param array<string, mixed>      $state
     */
    private function index(Request $request, ?array $session, array $state): Response
    {
        // The interface's page. It shows one of three panels: claim, sign in, or the app. An
        // unclaimed install says so and names the CLI command, which a visitor could learn
        // by trying to sign in anyway.
        $claimed = (bool) ($state['claimed'] ?? false);
        $signedIn = $session !== null;

        if (!$signedIn) {
            $cookie = $request->cookie((string) $this->config->get('auth.cookie_name', 'wgl_session'));

            if ($cookie !== '') {
                try {
                    $session = $this->resolveSession($request);
                    $signedIn = $session !== null;
                } catch (BridgeException) {
                    $signedIn = false;
                }
            }
        }

        return Response::html(View::page($this->config, [
            'claimed' => $claimed,
            'signed_in' => $signedIn,
            'owner' => (bool) ($session['user']['is_owner'] ?? false),
            'instance' => $session['instance'] ?? null,
            'config' => $session['config'] ?? '',
            'sudo' => $session['sudo'] ?? true,
            'images' => (string) ($session['images'] ?? ''),
            'cms_route' => (bool) ($state['cms_route'] ?? false),
            'cms_label' => (string) ($state['cms_label'] ?? ''),
            'locked_for' => (int) ($state['locked_for'] ?? 0),
            'site_origins' => $this->frameAncestors(),
        ]));
    }

    /**
     * Run, stop, publish or undo a plan. Only the fields of the one act are passed on.
     *
     * @param array{token: string, csrf: string} $auth
     */
    private function planAct(Request $request, array $auth, int $planId): Response
    {
        $do = $request->input('do');
        // A null that was sent is not one that was left out.
        $group = array_key_exists('group_id', $request->json) ? $request->json['group_id'] : 0;
        $after = array_key_exists('after', $request->json) ? $request->json['after'] : 0;
        $print = $request->json['print'] ?? null;

        // Publish and Undo go three drafts to a call: ten can take longer than the 30 seconds PHP gives a request.
        // 0 means the whole plan, so a value that cannot be read is refused and never read as 0.
        if (!in_array($do, ['run', 'stop', 'publish', 'undo'], true) || !is_int($group) || $group < 0 || !is_int($after) || $after < 0) {
            return Response::badRequest('That is not something a plan can do.');
        }

        $ids = static fn (mixed $list): array => is_array($list)
            ? array_slice(array_values(array_filter($list, static fn (mixed $id): bool => is_int($id) && $id > 0)), 0, 5000)
            : [];
        $groups = $request->json['groups'] ?? null;
        $more = match ($do) {
            'run' => ['groups' => $groups === null ? null : $ids($groups), 'leave_out' => $ids($request->json['leave_out'] ?? [])],
            'stop' => ['group_id' => $group],
            'publish' => ['group_id' => $group, 'after' => $after, 'sure' => ($request->json['sure'] ?? false) === true, 'off' => ($request->json['off'] ?? false) === true, 'print' => is_array($print) ? array_filter($print, 'is_string') : null, 'most' => 3, 'seconds' => 8, 'ip' => $request->ip],
            'undo' => ['group_id' => $group, 'after' => $after, 'most' => 3, 'seconds' => 8, 'ip' => $request->ip],
        };

        return Response::json($this->bridge->call('plan.' . $do, [...$auth, 'plan_id' => $planId, ...$more]));
    }

    /**
     * Announce a file to be sent in pieces. The daemon says how big a piece may be, and this
     * tier lowers that to what its own PHP will accept in one request.
     *
     * @param array{token: string, csrf: string} $auth
     */
    private function uploadBegin(Request $request, array $auth): Response
    {
        $result = $this->bridge->call('upload.begin', [
            ...$auth,
            'name' => $request->input('name'),
            'size' => $request->intInput('size'),
            'type' => $request->input('type'),
        ]);
        $result['piece_bytes'] = UploadLimits::forThisPhp((int) ($result['piece_bytes'] ?? 0));

        return Response::json($result, 201);
    }

    /**
     * Pass one piece of a file on to the daemon.
     *
     * The piece arrives as a real PHP upload, is read once with a bound, deleted from this
     * tier's temporary folder straight away, and forwarded as base64. This tier never keeps
     * a file: the daemon is the only process that does.
     *
     * @param array{token: string, csrf: string} $auth
     */
    private function uploadPiece(Request $request, array $auth, string $id): Response
    {
        $piece = $request->files['piece'] ?? null;

        if ($piece === null || $piece['error'] !== UPLOAD_ERR_OK || $piece['tmp_name'] === '') {
            $code = $piece['error'] ?? UPLOAD_ERR_NO_FILE;

            return Response::badRequest('Part of the file did not arrive (code ' . $code . ').');
        }

        try {
            // One byte over the largest piece, so a piece that is too big is seen as too big.
            $bytes = @file_get_contents($piece['tmp_name'], false, null, 0, Protocol::MAX_PIECE_BYTES + 1);
        } finally {
            @unlink($piece['tmp_name']);
        }

        if (!is_string($bytes) || $bytes === '') {
            return Response::badRequest('That part of the file was empty.');
        }

        if (strlen($bytes) > Protocol::MAX_PIECE_BYTES) {
            return Response::badRequest('That part of the file was too big.');
        }

        return Response::json($this->bridge->call('upload.piece', [
            ...$auth,
            'upload_id' => $id,
            'offset' => $request->intInput('offset', -1),
            'data' => base64_encode($bytes),
        ]));
    }

    /**
     * Fetch a picture that was attached, to show in the history.
     *
     * The daemon returns the type and the bytes. The type is checked against a fixed list of
     * four, so whatever the daemon says, this response is never anything but one of those
     * pictures, and `nosniff` stops a browser guessing otherwise.
     *
     * @param array{token: string, csrf: string} $auth
     */
    /**
     * A change as a download: text/x-diff, never rendered by the browser, named after the
     * change. The daemon builds the text (see Handler::changePatch()).
     *
     * @param array<string, mixed> $auth
     */
    /**
     * The month's report, opened in its own tab to read or print. It holds no script and
     * every value in it is escaped (Change\MonthReport).
     *
     * @param array<string, mixed> $result
     */
    private function report(array $result): Response
    {
        $name = (string) ($result['name'] ?? '');

        if (preg_match('/^webgentic-report-\d{4}-\d{2}\.html$/D', $name) !== 1) {
            return Response::notFound();
        }

        return new Response(200, (string) ($result['html'] ?? ''), [
            'Content-Type' => 'text/html; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline; filename="' . $name . '"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** A share link's page. An unknown or stopped link is a 404 with the same page shape. */
    private function sharePage(Request $request, string $token, string $message = '', bool $isError = false): Response
    {
        $view = $this->bridge->call('share.view', ['token' => substr($token, 0, 100), 'count_view' => $message === '']);
        $answered = $request->input('answered');

        if ($message === '' && in_array($answered, ['yes', 'no'], true)) {
            $message = $answered === 'yes'
                ? 'Thank you. Your "Looks good" has been passed on.'
                : 'Thank you. Your comment has been passed on.';
        }

        return Response::html(
            SharePage::html($view, $this->sharePath($token), $message, $isError),
            ($view['found'] ?? false) === true ? 200 : 404,
            ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow']
        );
    }

    private function shareAnswer(Request $request, string $token): Response
    {
        try {
            $result = $this->bridge->call('share.answer', [
                'token' => substr($token, 0, 100),
                'verdict' => $request->input('verdict'),
                'name' => mb_strcut($request->input('name'), 0, 400, 'UTF-8'),
                'comment' => mb_strcut($request->input('comment'), 0, 5000, 'UTF-8'),
                'ip' => $request->ip,
            ]);
        } catch (BridgeException $e) {
            if (!$e->refused) {
                throw $e;
            }

            return $this->sharePage($request, $token, $e->getMessage(), true);
        }

        return Response::redirect($this->sharePath($token) . '?answered=' . (($result['verdict'] ?? '') === 'yes' ? 'yes' : 'no'), 303);
    }

    /** The share page's own address, with the base path, for its form and the redirect after it. */
    private function sharePath(string $token): string
    {
        $token = preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $token) === 1 ? $token : 'x';

        return rtrim((string) $this->config->get('base_path', ''), '/') . '/share/' . $token;
    }

    private function changePatch(array $auth, int $id, string $path = ''): Response
    {
        $result = $this->bridge->call('change.patch', [...$auth, 'change_id' => $id] + ($path !== '' ? ['path' => $path] : []));
        $name = (string) ($result['name'] ?? '');

        if (preg_match('/^webgentic-change-\d+(-[A-Za-z0-9._-]{1,80})?\.patch$/D', $name) !== 1) {
            return Response::notFound();
        }

        return new Response(200, (string) ($result['patch'] ?? ''), [
            'Content-Type' => 'text/x-diff; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * One file of a change as a download. Always application/octet-stream with nosniff and an
     * attachment header, so a stylesheet or a page is saved, never shown or run in this origin.
     * The daemon checks the path is one of the change's files (Handler::changeFile()).
     *
     * @param array<string, mixed> $auth
     */
    private function changeFile(array $auth, int $id, string $path, string $version = 'after'): Response
    {
        $result = $this->bridge->call('change.file', [...$auth, 'change_id' => $id, 'path' => $path, 'version' => $version]);
        $name = (string) ($result['name'] ?? '');
        $bytes = base64_decode((string) ($result['content'] ?? ''), true);

        if (preg_match('/^[A-Za-z0-9_-][A-Za-z0-9._-]{0,119}$/D', $name) !== 1 || $bytes === false) {
            return Response::notFound();
        }

        return new Response(200, $bytes, [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * A file built by the daemon, sent as a download: a conversation as Markdown or the
     * diagnostics as JSON. The name must match the shape the daemon makes, so nothing else can
     * reach the Content-Disposition header.
     *
     * @param array<string, mixed> $result
     */
    private function download(array $result, string $kind): Response
    {
        $name = (string) ($result['name'] ?? '');

        if ($kind === 'csv') {
            $ok = preg_match('/^webgentic-changes-\d{8}\.csv$/D', $name) === 1;
            $body = (string) ($result['csv'] ?? '');
            $type = 'text/csv; charset=utf-8';
        } elseif ($kind === 'changes-json') {
            $ok = preg_match('/^webgentic-changes-\d{8}\.json$/D', $name) === 1;
            $body = (string) json_encode(
                $result['changes'] ?? [],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            ) . "\n";
            $type = 'application/json; charset=utf-8';
        } elseif ($kind === 'md' || $kind === 'receipt') {
            $ok = preg_match($kind === 'md' ? '/^webgentic-conversation-\d+\.md$/' : '/^webgentic-change-\d+-receipt\.md$/', $name) === 1;
            $body = (string) ($result['markdown'] ?? '');
            $type = 'text/markdown; charset=utf-8';
        } elseif ($kind === 'seo') {
            $ok = preg_match('/^webgentic-seo-\d{4}-\d\d-\d\d(?:\.md|-findings\.json)$/D', $name) === 1;
            $body = (string) ($result['text'] ?? '');
            $type = (str_ends_with($name, '.json') ? 'application/json' : 'text/markdown') . '; charset=utf-8';
        } else {
            $ok = preg_match('/^webgentic-diagnostics-\d{8}-\d{6}\.json$/D', $name) === 1;
            $body = (string) json_encode(
                $result['report'] ?? [],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            ) . "\n";
            $type = 'application/json; charset=utf-8';
        }

        if (!$ok) {
            return Response::notFound();
        }

        return new Response(200, $body, [
            'Content-Type' => $type,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function attachmentPreview(array $auth, string $id): Response
    {
        return self::picture($this->bridge->call('attachment.preview', [...$auth, 'attachment_id' => (int) $id]));
    }

    /** A picture from the service, shown in the page and never as anything else. @param array<string, mixed> $result */
    private static function picture(array $result): Response
    {
        $type = (string) ($result['type'] ?? '');
        $bytes = base64_decode((string) ($result['data'] ?? ''), true);

        $pictures = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];

        if (!in_array($type, $pictures, true) || !is_string($bytes) || $bytes === '') {
            return Response::notFound();
        }

        return new Response(200, $bytes, [
            'Content-Type' => $type,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function claim(Request $request): Response
    {
        $code = $request->input('code');
        $email = $request->input('email');
        $password = $request->input('password');

        if ($code === '' || $email === '' || $password === '') {
            return Response::badRequest('Enter the code from the installer, an email address and a password.');
        }

        try {
            $result = $this->bridge->call('auth.claim', [
                'code' => $code,
                'email' => $email,
                'password' => $password,
                'ip' => $request->ip,
                'user_agent' => $request->header('user-agent'),
            ]);
        } catch (BridgeException $e) {
            return Response::badRequest($e->getMessage());
        }

        /** @var array{token: string, expires_at: int} $session */
        $session = $result['session'];

        return Response::json(['claimed' => true, 'user' => $result['user']], 200, [
            'Set-Cookie' => $this->cookieFor($request, $session['token'], (int) $session['expires_at']),
        ]);
    }

    private function login(Request $request): Response
    {
        $email = $request->input('email');
        $password = $request->input('password');

        if ($email === '' || $password === '') {
            // The same 401 as a wrong password. A 400 would let someone probe the form
            // without counting towards the lockout.
            return Response::unauthenticated();
        }

        try {
            $result = $this->bridge->call('auth.login', [
                'email' => $email,
                'password' => $password,
                'ip' => $request->ip,
                'user_agent' => $request->header('user-agent'),
            ]);
        } catch (BridgeException) {
            return Response::unauthenticated();
        }

        if (($result['retry_after'] ?? 0) > 0) {
            return Response::tooManyRequests(
                (int) $result['retry_after'],
                'Too many attempts. Try again in ' . ceil(((int) $result['retry_after']) / 60) . ' minutes.'
            );
        }

        if (!($result['authenticated'] ?? false)) {
            // One answer for "no such account" and "wrong password", so a visitor cannot
            // learn which addresses exist on this install.
            return Response::unauthenticated();
        }

        /** @var array{token: string, expires_at: int} $session */
        $session = $result['session'];

        return Response::json(['user' => $result['user']], 200, [
            'Set-Cookie' => $this->cookieFor($request, $session['token'], (int) $session['expires_at']),
        ]);
    }

    private function cmsStart(Request $request): Response
    {
        try {
            $result = $this->bridge->call('cms.start', ['ip' => $request->ip]);
        } catch (BridgeException $e) {
            return Response::badRequest($e->getMessage());
        }

        // The binding cookie ties the sign-in to this browser. The callback is accepted only
        // from a browser that carries it, so a ticket captured elsewhere cannot be used.
        return Response::redirect((string) $result['url'])
            ->withHeader('Set-Cookie', $this->bindingCookie($request, (string) ($result['binding'] ?? ''), 600));
    }

    private function cmsCallback(Request $request): Response
    {
        try {
            $result = $this->bridge->call('cms.complete', [
                'query' => $request->query,
                'binding' => $request->cookie(self::BINDING_COOKIE),
                'ip' => $request->ip,
                'user_agent' => $request->header('user-agent'),
            ]);
        } catch (BridgeException) {
            return Response::unauthenticated();
        }

        if (!($result['authenticated'] ?? false)) {
            return Response::unauthenticated();
        }

        /** @var array{token: string, expires_at: int} $session */
        $session = $result['session'];

        // Redirect rather than return JSON: the browser got here by following a redirect
        // from the site's admin, so the person is looking at a page, not calling an API.
        return Response::redirect((string) $this->config->get('base_path', '/') . '/')
            ->withHeader('Set-Cookie', $this->cookieFor($request, $session['token'], (int) $session['expires_at']))
            ->withHeader('Set-Cookie', $this->bindingCookie($request, '', 0));
    }

    private function logout(Request $request): Response
    {
        $name = (string) $this->config->get('auth.cookie_name', 'wgl_session');

        try {
            $this->bridge->call('session.destroy', ['token' => $request->cookie($name)]);
        } catch (BridgeException) {
            // Sign-out succeeds for the browser even when the daemon is down. The cookie is
            // cleared either way and the session expires on its own.
        }

        return Response::noContent()->withHeader('Set-Cookie', $this->clearCookie($request));
    }

    // ------------------------------------------------------------------ shared --

    /**
     * @return array<string, mixed>|null
     * @throws BridgeException
     */
    private function resolveSession(Request $request): ?array
    {
        $name = (string) $this->config->get('auth.cookie_name', 'wgl_session');
        $token = $request->cookie($name);

        if ($token === '') {
            return null;
        }

        $result = $this->bridge->call('session.resolve', ['token' => $token]);

        if (!($result['authenticated'] ?? false)) {
            return null;
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private function claimState(): array
    {
        return $this->bridge->call('auth.claim_state');
    }

    private function cookieFor(Request $request, string $token, int $expiresAt): string
    {
        $parts = [
            (string) $this->config->get('auth.cookie_name', 'wgl_session') . '=' . $token,
            'Path=' . rtrim((string) $this->config->get('base_path', ''), '/') . '/',
            'HttpOnly',
            'SameSite=Lax',
            'Expires=' . gmdate('D, d M Y H:i:s \G\M\T', $expiresAt),
        ];

        if ($this->secure($request)) {
            $parts[] = 'Secure';
        }

        return implode('; ', $parts);
    }

    /** The short-lived cookie that binds a CMS sign-in to the browser that started it. */
    private function bindingCookie(Request $request, string $value, int $maxAge): string
    {
        $parts = [
            self::BINDING_COOKIE . '=' . $value,
            'Path=' . rtrim((string) $this->config->get('base_path', ''), '/') . '/auth/cms/',
            'HttpOnly',
            'SameSite=Lax',
            'Max-Age=' . max(0, $maxAge),
        ];

        if ($this->secure($request)) {
            $parts[] = 'Secure';
        }

        return implode('; ', $parts);
    }

    /**
     * Whether cookies get the Secure flag. Taken from the configured base_url, because a
     * proxy that terminates TLS in front of PHP makes the request itself look like plain HTTP.
     */
    private function secure(Request $request): bool
    {
        $scheme = parse_url((string) $this->config->get('base_url', ''), PHP_URL_SCHEME);

        return $scheme === 'https' || $request->secure;
    }

    private function cookieName(): string
    {
        return (string) $this->config->get('auth.cookie_name', 'wgl_session');
    }

    private function clearCookie(Request $request): string
    {
        $parts = [
            (string) $this->config->get('auth.cookie_name', 'wgl_session') . '=',
            'Path=' . rtrim((string) $this->config->get('base_path', ''), '/') . '/',
            'HttpOnly',
            'SameSite=Lax',
            'Max-Age=0',
        ];

        if ($this->secure($request)) {
            $parts[] = 'Secure';
        }

        return implode('; ', $parts);
    }

    /** @return list<string> */
    private function allowedOrigins(): array
    {
        $baseUrl = (string) $this->config->get('base_url', '');
        $origins = [];

        if ($baseUrl !== '') {
            $parts = parse_url($baseUrl);

            if (is_array($parts) && isset($parts['scheme'], $parts['host'])) {
                $origin = $parts['scheme'] . '://' . $parts['host'];

                if (isset($parts['port'])) {
                    $origin .= ':' . $parts['port'];
                }

                $origins[] = $origin;
            }
        }

        return $origins;
    }

    /**
     * The part of a page that was pointed at: its tag, its words with no spaces (what it is found
     * by), the picture names in it, and how many of them the page shows.
     *
     * @return array<string, mixed>
     */
    private static function partOf(Request $request): array
    {
        return [
            'tag' => substr($request->input('tag'), 0, 40),
            'key' => mb_strcut($request->input('key'), 0, 20000, 'UTF-8'),
            'words' => mb_strcut($request->input('words'), 0, 2000, 'UTF-8'),
            'pictures' => array_slice(array_values(array_filter((array) ($request->json['pictures'] ?? []), 'is_string')), 0, 20),
            'seen' => max(1, min(1000, is_int($request->json['seen'] ?? null) ? $request->json['seen'] : 1)),
            'depth' => max(0, min(50, is_int($request->json['depth'] ?? null) ? $request->json['depth'] : 0)),
        ];
    }

    /**
     * What the page shows beside a part, nearest first: each its tag and how its words start.
     *
     * @return list<string>|null
     */
    private static function besidePart(mixed $value): ?array
    {
        return is_array($value) ? array_map(
            static fn (mixed $one): string => is_string($one) ? mb_strcut($one, 0, 400, 'UTF-8') : '',
            array_slice(array_values($value), 0, 30)
        ) : null;
    }

    /**
     * The place a text fix was asked to change: "all", one listed place as {path, n}, or null.
     *
     * @return string|array{path: string, n: int}|null
     */
    private static function textFixPlace(mixed $value): string|array|null
    {
        if ($value === 'all') {
            return 'all';
        }

        if (
            is_array($value) && is_string($value['path'] ?? null) && is_int($value['n'] ?? null)
            && $value['n'] >= 1 && $value['n'] <= 100 && strlen($value['path']) <= 500
        ) {
            return ['path' => $value['path'], 'n' => $value['n']];
        }

        return null;
    }

    /** @return list<string> */
    private function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $out = [];

        foreach ($value as $item) {
            if (is_string($item) && trim($item) !== '') {
                $out[] = trim($item);
            }
        }

        return $out;
    }

    /** @param bool $owner Whether the service has already said that this is the owner asking. */
    private function bridgeDown(BridgeException $e, Request $request, bool $owner = false): Response
    {
        // The service answered and said no: pass its words on with a status that fits.
        if ($e->refused) {
            if (($e->data['unauthenticated'] ?? false) === true) {
                return Response::unauthenticated();
            }

            $status = ($e->data['conflict'] ?? false) === true ? 409 : 400;

            return Response::json(array_filter([
                'error' => $status === 409 ? 'conflict' : 'refused',
                'message' => $e->getMessage(),
                'paths' => $e->data['paths'] ?? null,
                'part_way' => $e->data['part_way'] ?? null,
                'another_draft' => $e->data['another_draft'] ?? null,
                'reference' => $e->data['reference'] ?? null,
            ], static fn ($value): bool => $value !== null), $status);
        }

        error_log('[webgentic-local] bridge: ' . $e->getMessage() . ' ' . $e->detail);

        $message = $e->getMessage();

        // What to type on the server is no business of a stranger. The log above has it.
        if (!$owner && str_starts_with($message, AgentClient::NOT_RUNNING)) {
            $message = AgentClient::NOT_RUNNING . ' Try again in a few minutes.';
        }

        // 503 rather than 500: the web tier is working and the daemon is not, and the person
        // reading the error can act on that.
        return Response::json([
            'error' => 'agent_unavailable',
            'message' => $message,
        ], 503, ['Retry-After' => '10']);
    }
}
