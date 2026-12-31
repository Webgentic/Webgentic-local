<?php

declare(strict_types=1);

namespace Webgentic\Local\Change;

/**
 * Fixed rules for code a change adds that writes to the website's database when it runs. Undo
 * takes the code away and puts back nothing it has written.
 *
 * Orders, refunds, payment settings, customers, user accounts, roles, tax and shipping are never
 * written by drafted code: that stops Publish. Prices, stock, coupons, settings and any other
 * rows are a caution in words an owner can act on. Reading and showing any of it is fine.
 *
 * PHP is read with PHP's own tokenizer and nothing in it is run. Only what the change adds
 * counts, so a file that already holds such code can still be edited.
 *
 * This is a floor, not a proof. A record is known by the names the code gives it (a table, a
 * function, a variable called $order), inside one file. Code that hides a name, reaches a record
 * through an object with an unhelpful name, calls into another file, or changes what a shopper
 * is charged through a filter without writing anything, is not seen. A person still reads it.
 */
final class DataRules
{
    public const KIND = 'shopdata';

    /** What is never written, and the words for it. */
    private const NEVER = [
        'orders' => 'orders or refunds',
        'payments' => 'payment records or payment settings',
        'customers' => 'customer details',
        'users' => 'user accounts',
        'roles' => 'what user accounts are allowed to do',
        'tax' => 'tax settings',
        'shipping' => 'delivery rules',
    ];

    /** What may be changed, though not as a side effect of a code file. */
    private const CAUTIONS = [
        'prices' => 'This code changes prices by itself when it runs. Undo removes the code but does not put the old prices back.',
        'stock' => 'This code changes stock levels by itself when it runs. Undo removes the code but does not put the old stock levels back.',
        'coupons' => 'This code changes coupons or discounts by itself when it runs. Undo removes the code but does not put the old ones back.',
        'settings' => 'This code changes saved settings by itself when it runs. Undo removes the code but does not put the old settings back.',
        'database' => 'This code writes to the website\'s database by itself when it runs. Undo removes the code but does not put the old data back.',
        'dynamic' => 'This code chooses what to run while it runs, near orders, customers or other shop records, so these checks cannot tell what it changes.',
        'unread' => 'This code builds a text too long for these checks to read, near orders, customers or other shop records, so they cannot tell what it changes.',
    ];

    /** Functions that write a record that is never written. */
    private const FUNCTIONS = [
        'wc_create_order' => 'orders', 'wc_update_order' => 'orders', 'wc_create_refund' => 'orders',
        'wc_add_order_item' => 'orders', 'wc_update_order_item' => 'orders', 'wc_delete_order_item' => 'orders',
        'wc_add_order_item_meta' => 'orders', 'wc_update_order_item_meta' => 'orders', 'wc_delete_order_item_meta' => 'orders',
        'wc_create_new_customer' => 'customers', 'wc_update_new_customer_past_orders' => 'customers',
        'wp_insert_user' => 'users', 'wp_create_user' => 'users', 'wp_update_user' => 'users', 'wp_delete_user' => 'users',
        'wpmu_create_user' => 'users', 'wpmu_delete_user' => 'users', 'register_new_user' => 'users', 'wp_set_password' => 'users',
        'reset_password' => 'users', 'add_user_meta' => 'users', 'update_user_meta' => 'users', 'delete_user_meta' => 'users',
        'update_user_option' => 'users', 'delete_user_option' => 'users', 'user_save' => 'users', 'user_delete' => 'users',
        'user_delete_multiple' => 'users', 'user_cancel' => 'users',
        'add_role' => 'roles', 'remove_role' => 'roles', 'grant_super_admin' => 'roles', 'revoke_super_admin' => 'roles',
        'add_user_to_blog' => 'roles', 'remove_user_from_blog' => 'roles', 'user_role_grant_permissions' => 'roles',
        'user_role_revoke_permissions' => 'roles', 'user_role_change_permissions' => 'roles',
        'wc_update_product_stock' => 'stock', 'wc_update_product_stock_status' => 'stock', 'wc_reduce_stock_levels' => 'stock',
        'wc_increase_stock_levels' => 'stock',
        'wp_insert_term' => 'database', 'wp_update_term' => 'database', 'wp_delete_term' => 'database',
        'wp_set_object_terms' => 'database', 'wp_insert_comment' => 'database', 'wp_update_comment' => 'database',
        'wp_delete_comment' => 'database', 'wp_insert_attachment' => 'database', 'wp_delete_attachment' => 'database',
        'add_term_meta' => 'database', 'update_term_meta' => 'database', 'delete_term_meta' => 'database',
        'update_comment_meta' => 'database', 'dbdelta' => 'database', 'set_theme_mod' => 'settings', 'remove_theme_mod' => 'settings',
    ];

    /** Functions that run a function given to them, and which argument it is. A hook's name is not it. */
    private const RUNS = [
        'call_user_func' => 0, 'call_user_func_array' => 0, 'array_map' => 0, 'register_shutdown_function' => 0,
        'forward_static_call' => 0, 'forward_static_call_array' => 0, 'array_walk' => 1, 'array_walk_recursive' => 1,
        'array_filter' => 1, 'usort' => 1, 'uasort' => 1, 'uksort' => 1, 'add_action' => 1, 'add_filter' => 1,
        'register_activation_hook' => 1, 'register_deactivation_hook' => 1,
    ];

    /** PHP and WordPress functions that hand back what they were given: a list, one of it, a filtered value. */
    private const PASSES = '/^(?:array_(?:filter|values|slice|reverse|merge|shift|pop)|reset|current|end|apply_filters)$/';

    /** The most tokens of one argument looked at: calls nested in calls would be copied over and over. */
    private const MOST_GIVEN = 4000;

    /** The most brackets round a value looked through, and whether a statement had more. */
    private const DEEPEST = 20;
    private static bool $deep = false;

    /** The longest text put together and read, and how much long text one file's variables keep. */
    private const LONGEST = 65536;
    private const ROOM = 4194304;

    /** How much long text the variables of the file being read have kept. */
    private static int $kept = 0;

    /** Stands, in one copy, for every text there was no room to keep: too long to read. */
    private static ?string $unread = null;

    /** Methods that keep a change to the object they are called on, or the object they are given. */
    private const KEEPS = [
        'save', 'save_meta_data', 'delete', 'deletebyid', 'trash', 'update_status', 'updatestatus', 'payment_complete',
        'add_order_note', 'add_product', 'calculate_totals', 'cancel', 'hold', 'unhold', 'capture', 'void', 'refund',
        'add_role', 'remove_role', 'set_role', 'add_cap', 'remove_cap', 'set_password', 'setpassword', 'createaccount',
        'changepassword', 'resetpassword', 'add_shipping_method', 'delete_shipping_method', 'addrole', 'removerole',
    ];

    /** A database's own writing methods, whose first argument is a table. */
    private const TABLE_WRITES = '/^(?:insert|update|delete|replace|merge|upsert|truncate|truncatetable|insertonduplicate|insertmultiple|insertarray|insertforce)$/';

    /** Classes of the platforms whose static calls write. */
    private const STATICS = [
        'wc_tax' => ['kind' => 'tax', 'methods' => '/^_?(?:insert|update|delete|create)_/'],
        'wc_shipping_zones' => ['kind' => 'shipping', 'methods' => '/^delete_/'],
        'user' => ['kind' => 'users', 'methods' => '/^create$/'],
        'role' => ['kind' => 'roles', 'methods' => '/^create$/'],
        'order' => ['kind' => 'orders', 'methods' => '/^create$/'],
        'payment' => ['kind' => 'payments', 'methods' => '/^create$/'],
    ];

    /** An SQL write: its words, the table, and what comes after the table. */
    private const SQL = '/\b(?<verb>insert(?:\s+(?:low_priority|delayed|high_priority|ignore))*(?:\s+into)?|replace(?:\s+(?:low_priority|delayed))*\s+into'
        . '|update(?:\s+(?:low_priority|ignore))*|delete(?:\s+(?:low_priority|quick|ignore))*(?:\s+[\w?.`]{1,80}(?:\s*,\s*[\w?.`]{1,80}){0,5})?\s+from'
        . '|truncate(?:\s+table)?|drop\s+table(?:\s+if\s+exists)?|alter\s+(?:ignore\s+)?table|rename\s+table)\s+(?<table>(?:(?:`[^`\r\n]{1,80}`|"[^"\r\n]{1,80}"|[\w?$]{1,80})\s*\.\s*)?[`"\']?[\w?.]{1,120}[`"\']?)(?=(?<after>.{0,120}))/is';

    /**
     * What a change adds that writes to the database: a row that stops Publish for a record that
     * is never written, a caution for the rest.
     *
     * @param list<FileDiff> $diffs
     * @return list<array{path: string, kind: string, status: string, line: ?int, message: string}>
     */
    public static function check(Stage $stage, array $diffs): array
    {
        $results = [];

        foreach ($diffs as $diff) {
            if ($diff->operation === FileDiff::DELETE || SyntaxCheck::kindOf($diff->path) !== 'php') {
                continue;
            }

            $now = self::findings((string) $stage->readStaged($diff->path));

            if ($now === []) {
                continue;
            }

            $live = $diff->operation === FileDiff::ADD ? '' : (string) $stage->readLive($diff->path);
            $had = array_count_values(array_column(self::findings($live), 'key'));
            $said = [];

            foreach ($now as $finding) {
                if (($had[$finding['key']] ?? 0) > 0) {
                    $had[$finding['key']]--;
                    continue;
                }

                // One row for each thing a file newly does, at the first place it does it.
                $said[$finding['what']] ??= [
                    'path' => $diff->path,
                    'kind' => self::KIND,
                    'status' => isset(self::NEVER[$finding['what']]) ? SyntaxCheck::FAILED : SyntaxCheck::CAUTION,
                    'line' => $finding['line'],
                    'message' => self::message($finding['what']),
                ];
            }

            array_push($results, ...array_values($said));
        }

        return $results;
    }

    private static function message(string $what): string
    {
        return isset(self::NEVER[$what])
            ? 'This code would change ' . self::NEVER[$what] . ' when it runs. Drafted code may never do that. Make that change in the website\'s own admin.'
            : self::CAUTIONS[$what];
    }

    /**
     * Every write one PHP file holds. The key is what is written and the words of the statement
     * that writes it, so the same code moved or indented is the same finding.
     *
     * @return list<array{what: string, line: int, key: string}>
     */
    public static function findings(string $code): array
    {
        $tokens = array_values(array_filter(\PhpToken::tokenize($code), static fn (\PhpToken $t): bool => !$t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML])));
        // Whether a name in this file speaks of shop records. Words in strings are not names,
        // except the name of a function that writes one.
        $names = [];

        foreach ($tokens as $token) {
            if (
                $token->is([T_VARIABLE, T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED])
                || ($token->is(T_CONSTANT_ENCAPSED_STRING) && isset(self::FUNCTIONS[self::base(self::unquote($token->text))]))
            ) {
                $names[] = $token->text;
            }
        }

        $beside = preg_match('/wpdb|order(?!_?by)|customer|user|payment|gateway|tax(?!onom)|shipping|price|stock|coupon/i', implode(' ', $names)) === 1;
        self::$kept = 0;
        $found = [];
        /** @var list<\PhpToken> $statement */
        $statement = [];
        $quoted = false;
        // Each open brace, true when it belongs to an expression: $order->{$method}().
        $braces = [];
        // What variables hold, function by function, each with the brace depth that ends it.
        $scopes = [[0, []]];

        $judge = static function () use (&$statement, &$scopes, &$found, $beside): void {
            if ($statement === []) {
                return;
            }

            $words = md5(implode(' ', array_column($statement, 'text')));

            foreach (self::statement($statement, $scopes[count($scopes) - 1][1], $beside) as [$what, $line, $on]) {
                $found[] = ['what' => $what, 'line' => $line, 'key' => $what . "\0" . $on . "\0" . $words];
            }
        };

        foreach ($tokens as $i => $token) {
            // By id too: the quote that opens b"..." reads b" and not ".
            if ($token->id === ord('"') || $token->is([T_START_HEREDOC, T_END_HEREDOC])) {
                $quoted = !$quoted;
            }

            if ($quoted || !$token->is([';', '{', '}', T_OPEN_TAG, T_CLOSE_TAG])) {
                $statement[] = $token;
                continue;
            }

            if ($token->is('{') && ($tokens[$i - 1] ?? null)?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, '$']) === true) {
                $braces[] = true;
                $statement[] = $token;
                continue;
            }

            if ($token->is('}') && array_pop($braces) === true) {
                $statement[] = $token;
                continue;
            }

            $judge();

            if ($token->is('{')) {
                $braces[] = false;
                $vars = self::entering($statement, $scopes[count($scopes) - 1][1]);

                if ($vars !== null) {
                    $scopes[] = [count($braces), $vars];
                }
            } elseif ($token->is('}') && count($scopes) > 1 && $scopes[count($scopes) - 1][0] > count($braces)) {
                array_pop($scopes);
            }

            $statement = [];
        }

        // Whatever is left is judged too, even inside a quote that never shut.
        $judge();

        return $found;
    }

    /**
     * What the variables hold inside the function whose body opens after this statement, or null
     * when it opens no function.
     *
     * @param list<\PhpToken> $tokens
     * @param array<string, array{text?: string, kind?: string, closure?: true}> $outer
     * @return array<string, array{text?: string, kind?: string, closure?: true}>|null
     */
    private static function entering(array $tokens, array $outer): ?array
    {
        for ($i = count($tokens) - 1; $i >= 0 && !$tokens[$i]->is(T_FUNCTION); $i--) {
        }

        if ($i < 0) {
            return null;
        }

        $vars = [];
        $used = false;

        for ($j = $i + 1, $count = count($tokens); $j < $count; $j++) {
            $used = $used || $tokens[$j]->is(T_USE);

            if (!$tokens[$j]->is(T_VARIABLE)) {
                continue;
            }

            if ($used) {
                $vars[$tokens[$j]->text] = $outer[$tokens[$j]->text] ?? [];
                continue;
            }

            // WC_Order|null &$order: back over the whole type, to the first that says something.
            for ($k = $j - 1; $k > $i && !$tokens[$k]->is([',', '(']); $k--) {
                $kind = $tokens[$k]->is([T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED])
                    ? self::named(ucfirst(self::last($tokens[$k]->text))) : null;

                if ($kind !== null) {
                    $vars[$tokens[$j]->text] = ['kind' => $kind];
                    break;
                }
            }
        }

        return $vars;
    }

    /**
     * Of a method only handed over, keep what names a record. [$this, 'save'] on a hook is how
     * every plugin saves its own things, and says nothing by itself.
     *
     * @param list<array{string, int, string}> $found
     * @return list<array{string, int, string}>
     */
    private static function telltale(array $found): array
    {
        return array_values(array_filter($found, static fn (array $one): bool => !in_array($one[0], ['database', 'settings'], true)));
    }

    /**
     * The writes in one statement, and what its variables hold afterwards.
     *
     * @param list<\PhpToken> $tokens
     * @param array<string, array{text?: string, kind?: string, closure?: true}> $vars
     * @return list<array{string, int, string}> What, the line, and the table or name written.
     */
    private static function statement(array $tokens, array &$vars, bool $beside): array
    {
        $pair = self::pairs($tokens);
        $before = $vars;
        $after = $vars;
        self::$deep = false;
        self::learn($tokens, $pair, $after);

        // $f = $f($id): while it runs, what a variable held still counts beside what it is given.
        $vars = $after;

        foreach ($before as $variable => $held) {
            $vars[$variable] = ($vars[$variable] ?? []) + $held;
        }

        $found = self::sql($tokens, $vars);

        foreach (self::calls($tokens, $pair, $vars) as $call) {
            if ($call['how'] === 'picked') {
                if ($beside) {
                    $found[] = ['dynamic', $call['line'], ''];
                }
            } elseif ($call['how'] === 'function') {
                array_push($found, ...self::function($call['name'], $call['args'], $vars, $call['line'], $tokens, $beside));
            } elseif ($call['how'] !== 'new') {
                array_push($found, ...self::method($call['name'], $call['words'], $call['kind'], $call['args'], $vars, $call['line'], $call['how'] === 'static'));
            }
        }

        foreach ($tokens as $i => $token) {
            // A class or code picked while it runs, with or without a bracket.
            if ($beside && ($token->is(T_EVAL) || ($token->is(T_VARIABLE) && ($tokens[$i - 1] ?? null)?->is(T_NEW) === true))) {
                $found[] = ['dynamic', $token->line, ''];
            }
        }

        if ($beside) {
            foreach (self::strings($tokens, $vars) as $string) {
                if (strlen($string) >= self::LONGEST) {
                    $found[] = ['unread', $tokens[0]->line, ''];
                    break;
                }
            }

            if (self::$deep) {
                $found[] = ['unread', $tokens[0]->line, 'deep'];
            }
        }

        $vars = $after;

        return $found;
    }

    /**
     * Where each bracket's partner is, both ways.
     *
     * @param list<\PhpToken> $tokens
     * @return array<int, int>
     */
    private static function pairs(array $tokens): array
    {
        $pair = [];
        $open = [];

        foreach ($tokens as $i => $token) {
            if ($token->is(['(', '[', '{', '${', T_ATTRIBUTE])) {
                $open[] = $i;
            } elseif ($token->is([')', ']', '}']) && $open !== []) {
                $from = array_pop($open);
                [$pair[$from], $pair[$i]] = [$i, $from];
            }
        }

        return $pair;
    }

    /**
     * Every call in a statement, wherever it stands: what is called, what it is called on and
     * what it is given. 'picked' is one whose name is only known while the code runs.
     *
     * @param list<\PhpToken> $tokens
     * @param array<int, int> $pair
     * @param array<string, array{text?: string, kind?: string, closure?: true}> $vars
     * @return \Generator<array{how: string, name: string, words: list<string>, kind: ?string, args: list<list<\PhpToken>>, line: int}>
     */
    private static function calls(array $tokens, array $pair, array $vars): \Generator
    {
        $link = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON];

        foreach ($tokens as $i => $token) {
            if (!$token->is('(') || $i === 0) {
                continue;
            }

            $called = $tokens[$i - 1];
            $before = $tokens[$i - 2] ?? null;
            $member = $before?->is($link) === true;
            $how = null;
            $name = '';
            $on = null;

            if ($called->is([T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED])) {
                if ($before?->is(T_FUNCTION) === true || ($before?->text === '&' && ($tokens[$i - 3] ?? null)?->is(T_FUNCTION) === true)) {
                    continue;
                }

                $how = $member ? ($before->is(T_DOUBLE_COLON) ? 'static' : 'method') : ($before?->is(T_NEW) === true ? 'new' : 'function');
                $name = self::base($called->text);
                $on = $member ? $i - 2 : null;
            } elseif ($called->is(T_VARIABLE)) {
                $kept = isset($vars[$called->text]['text']) ? self::base($vars[$called->text]['text']) : '';

                if ($member || $before?->is(T_NEW) === true) {
                    $how = 'picked';
                } elseif (isset($vars[$called->text]['closure']) || $before?->is([T_FUNCTION, T_FN]) === true) {
                    continue;
                } else {
                    [$how, $name] = preg_match('/^\w+$/', $kept) === 1 ? ['function', $kept] : ['picked', ''];
                }
            } elseif ($called->is(T_CONSTANT_ENCAPSED_STRING)) {
                [$how, $name] = ['function', self::base(self::unquote($called->text))];
            } elseif ($called->is([')', ']', '}'])) {
                $from = $pair[$i - 1] ?? null;
                $ahead = $from === null ? null : ($tokens[$from - 1] ?? null);

                if ($from === null || $ahead?->is([T_IF, T_ELSEIF, T_WHILE, T_FOR, T_FOREACH, T_SWITCH, T_FUNCTION, T_FN, T_USE, T_DECLARE]) === true) {
                    continue;
                }

                $written = $i - 1 - $from === 2 && $tokens[$from + 1]->is(T_CONSTANT_ENCAPSED_STRING) ? self::base(self::unquote($tokens[$from + 1]->text)) : null;

                if ($written === null || $called->is(']')) {
                    $how = 'picked';
                } elseif ($called->is('}') && $ahead?->is($link) === true) {
                    [$how, $name, $on] = [$ahead->is(T_DOUBLE_COLON) ? 'static' : 'method', $written, $from - 1];
                } else {
                    [$how, $name] = ['function', $written];
                }
            }

            if ($how === null) {
                continue;
            }

            [$words, $kind] = $on === null ? [[], null] : self::receiver($tokens, $pair, $vars, $on - 1, false);
            yield ['how' => $how, 'name' => $name, 'words' => $words, 'kind' => $kind, 'args' => self::arguments($tokens, $i, $pair), 'line' => $called->line];
        }
    }

    /**
     * What a method is called on, read backwards from where it ends: the names along the way,
     * head first, and the kind of record that leaves. $strict is for what a variable is given,
     * where only a telling name counts.
     *
     * @param list<\PhpToken> $tokens
     * @param array<int, int> $pair
     * @param array<string, array{text?: string, kind?: string, closure?: true}> $vars
     * @return array{list<string>, ?string}
     */
    private static function receiver(array $tokens, array $pair, array $vars, int $end, bool $strict, int $depth = 0): array
    {
        $link = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON];
        $word = [T_VARIABLE, T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED, T_STATIC];
        $steps = [];
        $kind = null;

        // Bounded: a very long chain is not read to its far end for every call in it.
        for ($i = $end; $i >= 0 && count($steps) < 48;) {
            $token = $tokens[$i];

            if ($token->is(']') && isset($pair[$i])) {
                $i = $pair[$i] - 1;
            } elseif ($token->is('}') && isset($pair[$i])) {
                $i = $pair[$i] - 2;
            } elseif ($token->is(')') && isset($pair[$i])) {
                $open = $pair[$i];
                $called = $tokens[$open - 1] ?? null;

                if ($called?->is($word) === true) {
                    $member = ($tokens[$open - 2] ?? null)?->is($link) === true;
                    $new = ($tokens[$open - 2] ?? null)?->is(T_NEW) === true;
                    $steps[] = [$member ? 'method' : ($new ? 'new' : 'function'), $called->text, $open];

                    if (!$member) {
                        break;
                    }
                    $i = $open - 3;
                } elseif ($called?->is([')', ']']) === true) {
                    $i = $open - 1;
                } elseif ($called?->is([T_ARRAY, T_ISSET, T_EMPTY, T_LIST]) === true) {
                    // A list is no record, whatever it holds.
                    break;
                } else {
                    // Brackets round an expression: (new WP_User(3))->set_role().
                    $inside = array_slice($tokens, $open + 1, $i - $open - 1);
                    $kind = self::source($inside, $vars, $depth + 1);
                    break;
                }
            } elseif ($token->is($word)) {
                if (($tokens[$i - 1] ?? null)?->is($link) === true) {
                    $steps[] = ['property', $token->text, $i];
                    $i -= 2;
                    continue;
                }

                $steps[] = [($tokens[$i - 1] ?? null)?->is(T_NEW) === true ? 'new' : ($token->is(T_VARIABLE) ? 'variable' : 'class'), $token->text, $i];
                break;
            } else {
                break;
            }
        }

        $words = [];

        foreach (array_reverse($steps) as [$step, $text, $at]) {
            $said = ltrim(self::last($text), '$');
            $lower = strtolower($said);
            $words[] = $said;

            $kind = match ($step) {
                'variable' => $vars[$text]['kind'] ?? ($strict ? self::telling($said) : self::named($said)),
                'new' => self::named($said),
                'class' => $strict ? self::telling($said) : self::named(ucfirst($said)),
                'property' => ($strict ? self::telling($said) : self::named($said)) ?? $kind,
                'function' => self::given($lower) ?? self::telling($said),
                // What a method gives back: named by the method, else still what it was called on.
                'method' => match (true) {
                    $lower === 'getstorage' => self::entity(self::unquote(($tokens[$at + 1] ?? null)?->text ?? '')) ?? $kind,
                    preg_match('/^(?:get_?)?(order|refund|invoice|customer|user|product|coupon)s?$/', $lower, $m) === 1 => self::named($m[1]),
                    default => $kind,
                },
            };
        }

        return [$words, $kind];
    }

    /** The kind of record a platform's function hands back. */
    private static function given(string $name): ?string
    {
        if (preg_match('/^wc_get_(order|product)s?$/', $name, $m) === 1) {
            return $m[1] === 'order' ? 'orders' : 'products';
        }

        return in_array($name, ['get_userdata', 'get_user_by', 'wp_get_current_user', 'get_users', 'user_load'], true) ? 'users' : null;
    }

    /** The kind a name gives away by itself: a factory, a repository, $order, WC_Customer. */
    private static function telling(string $name): ?string
    {
        return preg_match('/^(?:\w*(?:factory|repository)|wc_(?:order|customer|coupon|product|shipping)\w*|wp_user|user|order|customer)$/i', $name) === 1
            ? self::named($name) : null;
    }

    /**
     * Remember what a variable is given: the text of a table name, or what kind of record it is.
     *
     * @param list<\PhpToken> $tokens
     * @param array<int, int> $pair
     * @param array<string, array{text?: string, kind?: string, closure?: true}> $vars
     */
    private static function learn(array $tokens, array $pair, array &$vars): void
    {
        // foreach (wc_get_orders($args) as $one)
        if ($tokens[0]->is(T_FOREACH)) {
            for ($as = 0, $count = count($tokens); $as < $count && !$tokens[$as]->is(T_AS); $as++) {
            }

            $kind = self::source(array_slice($tokens, 2, max(0, $as - 2)), $vars);

            for ($j = $as + 1; $kind !== null && $j < $count; $j++) {
                if ($tokens[$j]->is(T_VARIABLE)) {
                    $vars[$tokens[$j]->text] = ['kind' => $kind];
                }
            }
        }

        // Every assignment, also one inside a condition.
        foreach ($tokens as $i => $sign) {
            $name = $tokens[$i - 1] ?? null;

            if (
                !$sign->is(['=', T_CONCAT_EQUAL, T_COALESCE_EQUAL]) || $name?->is(T_VARIABLE) !== true
                || ($tokens[$i - 2] ?? null)?->is([T_OBJECT_OPERATOR, T_DOUBLE_COLON]) === true
            ) {
                continue;
            }

            for ($end = $i + 1, $count = count($tokens); $end < $count && !$tokens[$end]->is([',', ')', ']', '}']); $end++) {
                $end = max($end, $pair[$end] ?? $end);
            }

            $value = array_slice($tokens, $i + 1, $end - $i - 1);
            $strings = self::strings($value, $vars);
            $holds = [];

            if (count($strings) === 1) {
                $text = substr(($sign->is(T_CONCAT_EQUAL) ? $vars[$name->text]['text'] ?? '' : '') . $strings[0], 0, self::LONGEST);

                if (strlen($text) > 1024 && (self::$kept += strlen($text)) > self::ROOM) {
                    $text = self::$unread ??= str_repeat(' ', self::LONGEST);
                }

                $holds['text'] = $text;
            }

            $kind = self::source($value, $vars);

            if ($kind !== null) {
                $holds['kind'] = $kind;
            }

            // A function written right here is no mystery when it is called.
            if ($value !== [] && $value[0]->is([T_FUNCTION, T_FN, T_STATIC]) && ($value[1] ?? null)?->is(T_DOUBLE_COLON) !== true) {
                $holds['closure'] = true;
            }

            // $o ??= null leaves there what was there: its text, and an order when it was one.
            if ($sign->is(T_COALESCE_EQUAL)) {
                $was = $vars[$name->text] ?? [];
                $told = in_array($was['kind'] ?? '', ['products', 'coupons', ''], true) && isset($holds['kind']);
                $holds = ($told ? ['kind' => $holds['kind']] : []) + $was + $holds;
            }

            $vars[$name->text] = $holds;
        }
    }

    /**
     * What an expression may turn out to be: either side of a choice, without the question asked.
     *
     * @param list<\PhpToken> $tokens
     * @return list<list<\PhpToken>>
     */
    private static function choices(array $tokens): array
    {
        $pair = self::pairs($tokens);
        $parts = [[]];
        $asks = false;

        for ($i = 0, $count = count($tokens); $i < $count; $i++) {
            if ($tokens[$i]->is(['?', ':', T_COALESCE])) {
                // Before a ? stands the question; before a ?: stands an answer too.
                if ($tokens[$i]->is('?') && !$asks && ($tokens[$i + 1] ?? null)?->is(':') !== true) {
                    [$parts, $asks] = [[], true];
                }
                $parts[] = [];
                continue;
            }

            for ($end = max($i, $pair[$i] ?? $i); $i < $end; $i++) {
                $parts[count($parts) - 1][] = $tokens[$i];
            }
            $parts[count($parts) - 1][] = $tokens[$i];
        }

        return array_values(array_filter($parts, static fn (array $part): bool => $part !== []));
    }

    /**
     * What kind of record a value is, from the head of what gives it: what a function is handed
     * says nothing about what it hands back. Either side of a choice counts.
     *
     * @param list<\PhpToken> $tokens
     * @param array<string, array{text?: string, kind?: string, closure?: true}> $vars
     */
    private static function source(array $tokens, array $vars, int $depth = 0): ?string
    {
        if ($depth > self::DEEPEST) {
            self::$deep = true;

            return null;
        }

        foreach (self::choices($tokens) as $part) {
            while ($part !== [] && ($part[0]->is(['&', '@', '!', T_CLONE, T_INT_CAST, T_OBJECT_CAST, T_ARRAY_CAST]) || $part[0]->text === '&')) {
                array_shift($part);
            }

            if ($part === []) {
                continue;
            }

            $pairs = self::pairs($part);

            if ($part[0]->is('(')) {
                $kind = self::source(array_slice($part, 1, max(0, ($pairs[0] ?? count($part)) - 1)), $vars, $depth + 1);
            } elseif (($part[1] ?? null)?->is('(') === true && preg_match(self::PASSES, self::base($part[0]->text)) === 1) {
                // apply_filters('name', $value): the value is what comes after the name.
                $given = self::arguments($part, 1, $pairs)[self::base($part[0]->text) === 'apply_filters' ? 1 : 0] ?? [];
                // $orders, by its name, when nothing else is known of it.
                $kind = self::source($given, $vars, $depth + 1)
                    ?? (count($given) === 1 && $given[0]->is(T_VARIABLE) ? self::telling(rtrim(ltrim($given[0]->text, '$'), 's')) : null);
            } elseif ($part[0]->is(T_NEW)) {
                $kind = self::named(self::last(($part[1] ?? $part[0])->text));
            } else {
                // Forward to where the first chain of names, calls and keys ends.
                for ($end = 0, $count = count($part); $end + 1 < $count; $end++) {
                    $next = $part[$end + 1];

                    if ($next->is(['(', '[', '{'])) {
                        $end = ($pairs[$end + 1] ?? $count - 1) - 1;
                    } elseif (
                        !$next->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON])
                        && !$part[$end]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON])
                    ) {
                        break;
                    }
                }

                $kind = self::receiver($part, $pairs, $vars, min($end, $count - 1), true, $depth)[1];
            }

            if ($kind !== null) {
                return $kind;
            }
        }

        return null;
    }

    /** What kind of record a name says it is, word by word, so sort_order is no order. */
    private static function named(string $name): ?string
    {
        $words = self::words($name);

        if (array_intersect($words, ['collection', 'query', 'criteria', 'builder', 'sort', 'menu', 'button', 'form', 'block', 'view', 'cache', 'session', 'file', 'path', 'log', 'logger', 'image']) !== []) {
            return null;
        }

        foreach (
            [
            'orders' => ['order', 'orders', 'refund', 'refunds', 'invoice', 'creditmemo'],
            'payments' => ['payment', 'payments', 'gateway', 'gateways'],
            'customers' => ['customer', 'customers'],
            'roles' => ['role', 'roles'],
            'users' => ['user', 'users', 'admin', 'account'],
            'tax' => ['tax'],
            'shipping' => ['shipping'],
            'coupons' => ['coupon', 'coupons'],
            'products' => ['product', 'products'],
            ] as $kind => $said
        ) {
            if (array_intersect($words, $said) !== []) {
                return $kind;
            }
        }

        return null;
    }

    /**
     * A name, or several, as whole small words: $catalogRepository holds no "log".
     *
     * @return list<string>
     */
    private static function words(string $names): array
    {
        return array_map('strtolower', preg_split('/[^A-Za-z0-9]+|(?<=[a-z0-9])(?=[A-Z])/', $names, -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    /** What a Drupal entity type is. */
    private static function entity(string $type): ?string
    {
        return match (true) {
            $type === 'user' => 'users',
            $type === 'user_role' => 'roles',
            str_starts_with($type, 'commerce_order') => 'orders',
            str_starts_with($type, 'commerce_payment') => 'payments',
            str_starts_with($type, 'commerce_tax') => 'tax',
            str_starts_with($type, 'commerce_shipping') => 'shipping',
            str_starts_with($type, 'commerce_promotion') => 'coupons',
            str_starts_with($type, 'commerce_product') => 'products',
            default => null,
        };
    }

    /**
     * A call of a plain function.
     *
     * @param list<list<\PhpToken>> $arguments
     * @param array<string, array{text?: string, kind?: string, closure?: true}> $vars
     * @param list<\PhpToken> $statement
     * @return list<array{string, int, string}>
     */
    private static function function(string $name, array $arguments, array $vars, int $line, array $statement, bool $beside): array
    {
        $text = static fn (int $at): string => self::strings($arguments[$at] ?? [], $vars)[0] ?? '?';
        $one = static fn (string $what, string $on = ''): array => [[$what, $line, $name . ' ' . $on]];

        if (isset(self::RUNS[$name])) {
            $callback = $arguments[self::RUNS[$name]] ?? [];

            // Named arguments come in any order.
            foreach ($arguments as $argument) {
                if (($argument[0] ?? null)?->text === 'callback' && ($argument[1] ?? null)?->text === ':') {
                    $callback = $argument;
                }
            }

            return self::handed($name, $callback, $arguments, $vars, $line, $statement, $beside);
        }

        if (isset(self::FUNCTIONS[$name])) {
            return $one(self::FUNCTIONS[$name]);
        }

        if (preg_match('/^(?:add|update|delete)_(?:site_|network_)?option$/', $name) === 1) {
            $option = $text(str_contains($name, 'network') ? 1 : 0);

            return $one(self::option($option), $option);
        }

        if (preg_match('/^(?:add|update|delete)_post_meta$/', $name) === 1) {
            return $one(self::field($text(1)), $text(1));
        }

        if (preg_match('/^(?:add|update|delete)_metadata$/', $name) === 1) {
            return $one(['user' => 'users', 'order_item' => 'orders'][$text(0)] ?? self::field($text(2)), $text(2));
        }

        if (preg_match('/^wp_(?:insert|update|delete|trash)_post$/', $name) === 1) {
            $words = implode(' ', array_column($statement, 'text'));
            $variable = ($arguments[0][0] ?? null)?->is(T_VARIABLE) === true ? self::named(ltrim($arguments[0][0]->text, '$')) : null;

            return $one(match (true) {
                self::meant([$words]) === 'orders' || $variable === 'orders' => 'orders',
                str_contains($words, 'shop_coupon') => 'coupons',
                default => 'database',
            });
        }

        return [];
    }

    /**
     * The function handed to one that runs it: 'wp_delete_user', [$order, 'update_status'] or a
     * variable.
     *
     * @param list<\PhpToken> $given
     * @param list<list<\PhpToken>> $arguments All the runner was given.
     * @param array<string, array{text?: string, kind?: string, closure?: true}> $vars
     * @param list<\PhpToken> $statement
     * @return list<array{string, int, string}>
     */
    private static function handed(string $runner, array $given, array $arguments, array $vars, int $line, array $statement, bool $beside): array
    {
        // array_map(callback: 'x', array: $ids) names what it gives.
        if (($given[1] ?? null)?->text === ':') {
            $given = array_slice($given, 2);
        }

        while (($given[0] ?? null)?->is('(') === true && (self::pairs($given)[0] ?? 0) === count($given) - 1) {
            $given = array_slice($given, 1, -1);
        }

        $choices = self::choices($given);

        // $remove ? 'wp_delete_user' : 'intval' is either.
        if (count($choices) > 1) {
            $found = [];

            foreach ($choices as $choice) {
                array_push($found, ...self::handed($runner, $choice, $arguments, $vars, $line, $statement, $beside));
            }

            return $found;
        }

        $first = $given[0] ?? null;

        if ($first === null) {
            return [];
        }

        // These run it here and now, with what comes after it; the others at another time.
        $now = preg_match('/^(?:call_user_func|forward_static_call)(_array)?$/', $runner, $kindOf) === 1;
        $rest = $now ? array_slice($arguments, 1) : [];

        if (isset($kindOf[1])) {
            $list = $rest[0] ?? [];
            $rest = ($list[0] ?? null)?->is(['[', T_ARRAY]) === true
                ? self::arguments($list, $list[0]->is('[') ? 0 : 1, self::pairs($list)) : [];
        }

        $judged = static fn (array $found): array => $now ? $found : self::telltale($found);

        if ($first->is(['[', T_ARRAY])) {
            $pair = self::pairs($given);
            $parts = self::arguments($given, $first->is('[') ? 0 : 1, $pair);
            $method = self::strings($parts[1] ?? [], $vars)[0] ?? null;

            if ($method === null || $parts[0] === []) {
                return $beside && $now ? [['dynamic', $line, '']] : [];
            }

            // ['WP_User', 'x'] and [WP_User::class, 'x'] name a class.
            $class = match (true) {
                count($parts[0]) === 1 && $parts[0][0]->is(T_CONSTANT_ENCAPSED_STRING) => self::unquote($parts[0][0]->text),
                count($parts[0]) === 3 && $parts[0][1]->is(T_DOUBLE_COLON) && strtolower($parts[0][2]->text) === 'class' => $parts[0][0]->text,
                default => null,
            };

            if ($class !== null) {
                return $judged(self::method(strtolower($method), [self::last($class)], self::named(self::last($class)), $rest, $vars, $line, true));
            }

            [$words, $kind] = self::receiver($parts[0], self::pairs($parts[0]), $vars, count($parts[0]) - 1, false);

            return $judged(self::method(strtolower($method), $words, $kind, $rest, $vars, $line, false));
        }

        $name = match (true) {
            count($given) === 1 && $first->is(T_CONSTANT_ENCAPSED_STRING) => self::unquote($first->text),
            count($given) === 1 && $first->is(T_VARIABLE) => $vars[$first->text]['text'] ?? null,
            default => null,
        };

        if ($name === null) {
            return $beside && $now && $first->is(T_VARIABLE) && !isset($vars[$first->text]['closure'])
                ? [['dynamic', $line, '']] : [];
        }

        if (str_contains($name, '::')) {
            [$class, $method] = explode('::', $name, 2);

            return $judged(self::method(strtolower($method), [self::last($class)], self::named(self::last($class)), $rest, $vars, $line, true));
        }

        $name = self::base($name);

        // A runner handed to a runner: what it will run cannot be told, unless it is given here.
        // array_map('array_filter', $rows) runs nothing: what it hands over is only a list.
        if (isset(self::RUNS[$name]) && $rest === []) {
            return $beside && (self::RUNS[$name] === 0 || count($arguments) > 2) ? [['dynamic', $line, '']] : [];
        }

        return self::function($name, $rest, $vars, $line, $statement, $beside);
    }

    /**
     * A table that is not protected may still hold such a record: an order kept the old way is a
     * post, and payment settings are options. Said by the other words of the statement.
     *
     * @param list<string> $strings
     */
    private static function meant(array $strings): ?string
    {
        $words = implode("\n", $strings);

        // Without regard to capitals, as the database compares them.
        return match (true) {
            preg_match('/shop_order|\bwc-(?:completed|processing|refunded|cancelled|on-hold|pending|failed)\b|\b_(?:order_total|customer_user)\b/i', $words) === 1 => 'orders',
            preg_match('/\b_billing_|\b_shipping_(?:address|first|last|postcode)/i', $words) === 1 => 'customers',
            preg_match('/woocommerce_\w*?(?:bacs|cheque|cod|paypal|ppcp|stripe|gateway)\w*_settings/i', $words) === 1 => 'payments',
            preg_match('/\bwp_user_roles\b|\bdefault_role\b/i', $words) === 1 => 'roles',
            default => null,
        };
    }

    /** What a saved setting of WordPress or WooCommerce holds, however it is written. */
    private static function option(string $name): string
    {
        return match (true) {
            preg_match('/^woocommerce_(?:calc_taxes|tax_|prices_include_tax)/i', $name) === 1 => 'tax',
            preg_match('/^woocommerce_(?:ship|flat_rate|free_shipping|local_pickup)/i', $name) === 1 => 'shipping',
            preg_match('/^woocommerce_(?:.*_settings$|.*gateway|.*_accounts$|bacs|cheque|cod|paypal|ppcp|stripe)/i', $name) === 1 => 'payments',
            preg_match('/^(?:default_role|users_can_register|admin_email|new_admin_email)$|user_roles$/i', $name) === 1 => 'roles',
            default => 'settings',
        };
    }

    /**
     * What is written to the options table, by the option names among some strings.
     *
     * @param list<string> $strings
     */
    private static function options(array $strings): string
    {
        preg_match_all('/\w+/', implode(' ', $strings), $words);

        foreach ($words[0] as $word) {
            if (self::option($word) !== 'settings') {
                return self::option($word);
            }
        }

        return 'settings';
    }

    /** What a field of a post holds: an order kept the old way is a post too. */
    private static function field(string $key): string
    {
        return match (true) {
            preg_match('/^_(?:billing_|shipping_(?:first|last|company|address|city|state|postcode|country|phone|email))/', $key) === 1 => 'customers',
            preg_match('/^_(?:order_|customer_user$|payment_method|transaction_id$|paid_date$|date_paid$|refund_)/', $key) === 1 => 'orders',
            preg_match('/^_tax_(?:class|status)$/', $key) === 1 => 'tax',
            preg_match('/^_(?:price|regular_price|sale_price)/', $key) === 1 => 'prices',
            preg_match('/^_(?:stock|manage_stock$|backorders$)/', $key) === 1 => 'stock',
            default => 'database',
        };
    }

    /**
     * @param list<string> $words The names along the chain before this method.
     * @param list<list<\PhpToken>> $arguments
     * @param array<string, array{text?: string, kind?: string, closure?: true}> $vars
     * @return list<array{string, int, string}>
     */
    private static function method(string $name, array $words, ?string $kind, array $arguments, array $vars, int $line, bool $static): array
    {
        $chain = strtolower(implode(' ', $words));
        $said = self::words(implode(' ', $words));
        $has = static fn (string ...$any): bool => array_intersect($said, $any) !== [];
        $ends = static fn (string $pattern): bool => preg_grep($pattern, $said) !== [];
        $text = self::strings($arguments[0] ?? [], $vars)[0] ?? '?';
        $one = static fn (string $what, string $on = ''): array => [[$what, $line, $chain . ' ' . $name . ' ' . $on]];
        $head = strtolower($words[0] ?? '');

        if ($static && isset(self::STATICS[$head]) && preg_match(self::STATICS[$head]['methods'], $name) === 1) {
            return $one(self::STATICS[$head]['kind']);
        }

        // A database: $wpdb, a PDO or Magento connection, \Drupal::database().
        if (preg_match(self::TABLE_WRITES, $name) === 1 && ($ends('/db$/') || $has('database', 'connection', 'conn', 'adapter', 'dbh', 'pdo'))) {
            $strings = [];

            foreach ($arguments as $argument) {
                array_push($strings, ...self::arrayStrings($argument), ...self::strings($argument, $vars));
            }

            $table = self::table($text)
                ?? (preg_match('/(?:^|[_?])options$/i', $text) === 1 ? self::options($strings) : self::meant($strings));

            return $table === null ? $one($has('state') ? 'settings' : 'database', $text) : $one($table, $text);
        }

        // Magento's saved configuration.
        if (in_array($name, ['save', 'saveconfig', 'delete', 'deleteconfig'], true) && ($ends('/config$/') || $has('writer', 'configuration'))) {
            return $one(match (explode('/', $text)[0]) {
                'payment' => 'payments',
                'tax' => 'tax',
                'carriers', 'shipping' => 'shipping',
                'customer' => 'customers',
                'admin' => 'users',
                default => 'settings',
            }, $text);
        }

        // Drupal's saved configuration: only a change asks for it to be editable.
        if ($name === 'geteditable') {
            return $one(match (true) {
                str_starts_with($text, 'commerce_payment') => 'payments',
                str_starts_with($text, 'commerce_tax') => 'tax',
                str_starts_with($text, 'commerce_shipping') => 'shipping',
                str_starts_with($text, 'user.role') || $text === 'user.settings' => 'roles',
                default => 'settings',
            }, $text);
        }

        if (in_array($name, ['set', 'setmultiple', 'delete'], true) && $has('state')) {
            return $one('settings', $text);
        }

        if (preg_match('/^set_?(?:regular_?|sale_?|special_?|base_?|final_?|custom_?)?price$/', $name) === 1) {
            return $one('prices');
        }

        if (preg_match('/^set_?(?:stock_quantity|stock_status|manage_stock|qty)$/', $name) === 1) {
            return $one('stock');
        }

        if ($name === 'update_option' && ($kind === 'payments' || $kind === 'shipping')) {
            return $one($kind);
        }

        if (!in_array($name, self::KEEPS, true) && !($name === 'execute' && $has('refund', 'refunds'))) {
            return [];
        }

        // A cache, a session or a file of our own is no shop record, whatever it is handed.
        $own = $has('cache', 'session', 'image', 'editor', 'cookie', 'file', 'files', 'filesystem', 'dir', 'directory', 'log', 'logger');
        $records = $has('repository', 'resource', 'manager', 'storage');
        // What is saved is what is handed over, else what the method is called on.
        $given = null;

        if (($arguments[0][0] ?? null)?->is(T_VARIABLE) === true && (!$own || $records)) {
            // By its name only where the thing called keeps records: $orderRepository->save($order).
            $given = $vars[$arguments[0][0]->text]['kind'] ?? ($records ? self::named(ltrim($arguments[0][0]->text, '$')) : null);
        }
        $record = isset(self::NEVER[$given ?? '']) ? $given : ($kind ?? $given);

        if ($record !== null && isset(self::NEVER[$record])) {
            return $one($record);
        }

        if ($record === 'coupons') {
            return $one('coupons');
        }

        if ($record === 'products') {
            return $one('database');
        }

        return in_array($name, ['save', 'save_meta_data', 'deletebyid'], true) && !$own ? $one('database') : [];
    }

    /** What a table that is never written holds, a price or discount table, or null. */
    private static function table(string $name): ?string
    {
        // The last part of `shop`.`wp_users`, without its quotes.
        $parts = explode('.', $name);
        $name = ltrim(strtolower(trim((string) end($parts), " `\"'")), '?_');

        // Prices and discount rules may change, with a caution.
        if (preg_match('/(?:^|_)catalog_product_entity_decimal$/', $name) === 1) {
            return 'prices';
        }

        if (preg_match('/(?:^|_)(?:salesrule|catalogrule)(?:_coupon|_product|_product_price)?$/', $name) === 1) {
            return 'coupons';
        }

        foreach (DenyList::PROTECTED_TABLES as $table) {
            $bare = (string) preg_replace('/^wp_/', '', $table);

            // With any prefix: wp_users, shop7_users, ?users.
            if ($name === $bare || str_ends_with($name, '_' . $bare)) {
                return match (true) {
                    preg_match('/order|sales_|quote/', $bare) === 1 && !str_contains($bare, 'tax') => 'orders',
                    str_contains($bare, 'customer') => 'customers',
                    preg_match('/tax/', $bare) === 1 => 'tax',
                    str_contains($bare, 'shipping') => 'shipping',
                    preg_match('/payment|core_config/', $bare) === 1 => 'payments',
                    preg_match('/role|authorization/', $bare) === 1 => 'roles',
                    preg_match('/user|admin|oauth/', $bare) === 1 => 'users',
                    default => 'orders',
                };
            }
        }

        return null;
    }

    /**
     * SQL that writes, in the strings of one statement.
     *
     * @param list<\PhpToken> $tokens
     * @param array<string, array{text?: string, kind?: string}> $vars
     * @return list<array{string, int, string}>
     */
    private static function sql(array $tokens, array $vars): array
    {
        $strings = self::strings($tokens, $vars);
        $queries = preg_match('/(?:->|::)\s*(?:query|exec|execute|prepare|get_results|get_var|get_row|get_col)\s*\(|mysqli?_query\s*\(/i', implode('', array_column($tokens, 'text'))) === 1;
        $found = [];

        foreach ($strings as $string) {
            $string = (string) preg_replace('/%(?:\d+\$)?[si]/', '?', $string);

            // A string too awkward to read is not a clean one.
            if (preg_match_all(self::SQL, $string, $writes, PREG_SET_ORDER) === false) {
                $found[] = ['database', $tokens[0]->line, 'unread'];
                continue;
            }

            foreach ($writes as $write) {
                $verb = strtolower(strtok($write['verb'], " \t\r\n") ?: '');
                $after = $write['after'];
                $capitals = strtoupper(substr($write['verb'], 0, 6)) === substr($write['verb'], 0, 6);
                $ends = trim($after) === '' && ($capitals || $queries);

                // Words on a button are not SQL: "Update your profile", "Delete from basket".
                $sql = $ends || match ($verb) {
                    'update' => preg_match('/^\s*(?:,|(?:(?:as\s+)?\w+\s+)?(?:set\b|(?:(?:inner|left|right|cross)\s+)?(?:outer\s+)?join\b))/i', $after) === 1,
                    'insert', 'replace' => preg_match('/^\s*(?:\(|(?:set|values?|select)\b)/i', $after) === 1,
                    'delete' => preg_match('/^\s*(?:;|\)|(?:where|order\s+by|limit|using)\b|(?:(?:as\s+)?\w+\s+)?(?:where|join|inner|left)\b)/i', $after) === 1,
                    default => $capitals || $queries,
                };

                if (!$sql) {
                    continue;
                }

                $table = self::table($write['table']);

                // A table put in from elsewhere in the statement, as sprintf and prepare do.
                if ($table === null && str_contains($write['table'], '?')) {
                    foreach ($strings as $other) {
                        $table ??= preg_match('/^\w+$/', $other) === 1 ? self::table($other) : null;
                    }

                    foreach ($tokens as $i => $token) {
                        if ($token->text === '$wpdb' && ($tokens[$i + 2] ?? null)?->is(T_STRING) === true) {
                            $table ??= self::table('wp_' . $tokens[$i + 2]->text);
                        }
                    }
                }

                if ($table === null && preg_match('/options[`"\']?$/i', $write['table']) === 1) {
                    $table = self::options($strings);
                }

                $what = $table ?? self::meant($strings) ?? match (true) {
                    preg_match('/\b_(?:price|regular_price|sale_price)\b/', $string) === 1 => 'prices',
                    preg_match('/\b_stock(?:_status)?\b/', $string) === 1 => 'stock',
                    default => 'database',
                };
                $found[] = [$what, $tokens[0]->line, $write['table']];
            }
        }

        return $found;
    }

    /**
     * The strings a statement writes out, with what is joined to them: the table prefix as wp_,
     * a WordPress table by its property, a variable by what it was given, anything else as ?.
     *
     * @param list<\PhpToken> $tokens
     * @param array<string, array{text?: string, kind?: string}> $vars
     * @return list<string>
     */
    private static function strings(array $tokens, array $vars): array
    {
        $strings = [];
        $current = null;
        $joined = false;

        for ($i = 0, $count = count($tokens); $i < $count; $i++) {
            $token = $tokens[$i];
            $piece = null;

            if ($token->is('.')) {
                $joined = true;
                continue;
            }

            if ($token->is(T_CONSTANT_ENCAPSED_STRING)) {
                $piece = self::unquote($token->text);
            } elseif ($token->id === ord('"') || $token->is(T_START_HEREDOC)) {
                $piece = '';

                for ($i++; $i < $count && $tokens[$i]->id !== ord('"') && !$tokens[$i]->is(T_END_HEREDOC); $i++) {
                    if ($tokens[$i]->is(T_ENCAPSED_AND_WHITESPACE)) {
                        $piece .= $tokens[$i]->text;
                    } elseif ($tokens[$i]->is(T_VARIABLE)) {
                        [$value, $i] = self::value($tokens, $i, $vars, true);
                        $piece = substr($piece . $value, 0, self::LONGEST);
                    }
                }
            } elseif ($token->is(T_VARIABLE)) {
                [$piece, $i] = self::value($tokens, $i, $vars, $joined);
            } elseif ($token->is([T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED]) && ($joined || ($tokens[$i + 1] ?? null)?->is('.') === true)) {
                // A constant or a call joined to a string.
                $piece = '?';
                $i = ($tokens[$i + 1] ?? null)?->is('(') === true ? self::closing($tokens, $i + 1) : $i;
            }

            if ($piece === null) {
                if ($current !== null) {
                    $strings[] = $current;
                }

                [$current, $joined] = [null, false];
                continue;
            }

            if ($current !== null && $joined) {
                $current = substr($current . $piece, 0, self::LONGEST);
            } else {
                if ($current !== null) {
                    $strings[] = $current;
                }

                $current = $piece;
            }

            $joined = false;
        }

        if ($current !== null) {
            $strings[] = $current;
        }

        // A lone unknown says nothing.
        return array_values(array_filter($strings, static fn (string $s): bool => $s !== '?' && $s !== ''));
    }

    /**
     * Every written-out string among some tokens, the written parts of "{$x}_roles" too.
     *
     * @param list<\PhpToken> $tokens
     * @return list<string>
     */
    private static function arrayStrings(array $tokens): array
    {
        return array_values(array_map(
            static fn (\PhpToken $t): string => $t->is(T_CONSTANT_ENCAPSED_STRING) ? self::unquote($t->text) : $t->text,
            array_filter($tokens, static fn (\PhpToken $t): bool => $t->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE]))
        ));
    }

    /**
     * A variable with its properties and calls, as text, and where it ends.
     *
     * @param list<\PhpToken> $tokens
     * @param array<string, array{text?: string, kind?: string}> $vars
     * @return array{string, int}
     */
    private static function value(array $tokens, int $at, array $vars, bool $joined): array
    {
        $name = $tokens[$at]->text;
        $database = preg_match('/wpdb|db\b/i', $name) === 1;
        $value = $name === '$table_prefix' ? 'wp_' : $vars[$name]['text'] ?? '?';

        for ($i = $at + 1; ($tokens[$i] ?? null) !== null; $i++) {
            if ($tokens[$i]->is('[')) {
                $i = self::closing($tokens, $i);
                $value = '?';
                continue;
            }

            if (
                !$tokens[$i]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON])
                || ($tokens[$i + 1] ?? null)?->is(T_STRING) !== true
            ) {
                break;
            }

            $member = $tokens[++$i]->text;

            if (($tokens[$i + 1] ?? null)?->is('(') === true) {
                $named = in_array(strtolower($member), ['gettablename', 'gettable'], true);

                // $wpdb->query( is not part of a string: what it is given is read on its own.
                if (!$named && !$joined) {
                    return ['?', $i - 2];
                }

                $value = $named ? self::unquote(($tokens[$i + 2] ?? null)?->text ?? '?') : '?';
                $i = self::closing($tokens, $i + 1);
                continue;
            }

            $database = $database || preg_match('/wpdb|db\b/i', $member) === 1;
            $value = match (true) {
                in_array($member, ['prefix', 'base_prefix'], true) => 'wp_',
                $database && preg_match('/wpdb|db\b/i', $member) !== 1 => 'wp_' . $member,
                default => '?',
            };
        }

        return [$value, $i - 1];
    }

    private static function unquote(string $text): string
    {
        return preg_match('/^b?([\'"])(.*)\1$/is', $text, $m) === 1 ? str_replace('\\\\', '\\', $m[2]) : $text;
    }

    /** A function's name without its namespace, in small letters. */
    private static function base(string $name): string
    {
        $at = strrpos($name, '\\');

        return strtolower($at === false ? $name : substr($name, $at + 1));
    }

    /** The same, with its capitals kept, for splitting into words. */
    private static function last(string $name): string
    {
        $at = strrpos($name, '\\');

        return $at === false ? $name : substr($name, $at + 1);
    }

    /**
     * The arguments of a call whose bracket opens at $open.
     *
     * @param list<\PhpToken> $tokens
     * @param array<int, int> $pair
     * @return list<list<\PhpToken>>
     */
    private static function arguments(array $tokens, int $open, array $pair): array
    {
        // A bracket left open by a function's body runs to the end of what there is.
        $end = $pair[$open] ?? count($tokens);
        $arguments = [[]];

        $taken = 0;

        for ($i = $open + 1; $i < $end; $i++) {
            if ($tokens[$i]->is(',')) {
                $arguments[] = [];
                $taken = 0;
                continue;
            }

            // What a bracket holds goes along with it, commas and all.
            for ($to = max($i, $pair[$i] ?? $i); $i <= $to; $i++) {
                if ($taken++ < self::MOST_GIVEN) {
                    $arguments[count($arguments) - 1][] = $tokens[$i];
                } else {
                    $i = $to;
                }
            }
            $i = $to;
        }

        return $arguments;
    }

    /**
     * Where the bracket at $open shuts, or the end of the tokens.
     *
     * @param list<\PhpToken> $tokens
     */
    private static function closing(array $tokens, int $open): int
    {
        $depth = 0;

        for ($i = $open, $count = count($tokens); $i < $count; $i++) {
            $depth += $tokens[$i]->is(['(', '[']) ? 1 : ($tokens[$i]->is([')', ']']) ? -1 : 0);

            if ($depth <= 0) {
                return $i;
            }
        }

        return count($tokens);
    }
}
