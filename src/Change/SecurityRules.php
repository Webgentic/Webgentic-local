<?php

declare(strict_types=1);

namespace Webgentic\Local\Change;

/**
 * Fixed security rules for code a change adds: mistakes that hand a visitor the site.
 *
 * No model takes part. PHP is read with PHP's own tokenizer and nothing in it is run. The rules
 * follow what a visitor sends (the address, a form, a cookie, an uploaded file's name) from
 * where it is read to where it does harm, inside one function and through the other functions
 * of the same file: into code or a server command, a database query, the page, a file's name, a
 * redirect. A value that went through a cast, a check such as in_array() or a function known to
 * make it safe for that place counts as handled. One that went through a function the rules do
 * not know may or may not be: that is a caution, and says which function.
 *
 * A finding the live file did not have blocks Publish. One that was there already does not stop
 * a small edit around it: it is shown as a caution. The rules are a floor, not a review: they do
 * not follow a value between files or through a class, and docs/threat-model.md says so.
 */
final class SecurityRules
{
    public const KIND = 'security';
    /** The kind of a finding the rules are not sure of: a caution, never a refusal. */
    public const UNSURE = 'unsure';
    /** The kind of a script the rules did not read: a caution. */
    public const UNREAD_KIND = 'unread';

    /**
     * HTML that can run a script, load another page or send a visitor away: a script, a frame, an
     * object or a base tag, an on...= handler, a javascript: address (a browser reads past a line
     * break in it), a refresh, and a form or button that sends to another site.
     */
    private const MARKUP_SCRIPT = '~<(?:script|iframe|object|embed|base)\b|[\s"\'/]on[a-z]{3,}\s*='
        . '|j\s*a\s*v\s*a\s*s\s*c\s*r\s*i\s*p\s*t\s*:|http-equiv\s*+=\s*+["\']?+\s*+refresh'
        . '|[\s"\'/](?:form)?action\s*+=(?!>)(?:[^>]|(?<=[-=])>){0,300}?(?:https?:|[/\\\\]\s*+[/\\\\])~i';

    /**
     * An action on this site, whole and in its quotes: a path, a ? or a #, or nothing. No colon,
     * space, backslash, code or numbered character is in it, nor a gap to fill in such as %s. One
     * that starts with a plus is a script joining a name in: '<form action='+where+'>'.
     */
    private const OWN_ACTION = 'action\s{0,20}+=\s{0,20}+(?!["\']?//|["\']\+|["\']?[\w./?#=+\~,;@&%-]{0,300}(?:&#|%(?![0-9a-f]{2})))'
        . '(?:"[\w./?#=+\~,;@&%-]{0,300}+"|\'[\w./?#=+\~,;@&%-]{0,300}+\'|[\w./?#=+\~,;@&%-]{1,300}+(?=[\s>]))';

    /**
     * A form that cannot be read from its first letter to its closing bracket, or that does not
     * post to this site, and a button that sends its form anywhere but to this site. It is written
     * as what a good one looks like, so whatever it does not know is held. Every run has a limit.
     * A script is read for both as well, where a form is written out in its quotes: there an
     * action property (button.formAction) is left to ACTION_AWAY_SCRIPT, which knows backticks.
     */
    private const FORM_TAG = '<form(?![\w:.-])(?!(?:[\s/]{1,100}+(?:' . self::OWN_ACTION
        . '|(?!action[\s=/>])[a-z][\w-]{0,60}+(?:\s{0,20}+=\s{0,20}+(?:"[^"<{$%]{0,300}+"|\'[^\'<{$%]{0,300}+\'|[^\s"\'<>=`{$%]{1,300}+))?+)){0,40}+[\s/]{0,100}+>)';
    private const FORM_UNREAD = '~' . self::FORM_TAG . '|(?<![\w$-])form(?=action)(?!' . self::OWN_ACTION . ')~i';
    private const FORM_UNREAD_SCRIPT = '~' . self::FORM_TAG . '|(?<![\w$.-])form(?=action)(?!' . self::OWN_ACTION . ')~i';

    /**
     * White space and notes, between two words of code. Every run has a limit, or a file of
     * nothing but notes would take minutes: a note longer than 600 letters, and a fourth note in
     * a row, are not read past. A key with no quotes is found under any number of notes when it
     * starts its line: see ACTION_BEFORE.
     */
    private const GAP = '\s*+(?:(?:/\*(?s:.{0,600}?)\*/|//[^\n]{0,600}+\n|\{\#(?s:.{0,600}?)\#\})\s*+){0,3}+';

    /** The name of a form's address as a key, in its quotes: Drupal's is #action. */
    private const ACTION_KEY = '["\'`]\#?(?:form)?action["\'`]';

    /** The same as a property: by its dot, by PHP's arrow, or in brackets. */
    private const ACTION_PROPERTY = '(?:(?:\.|->)' . self::GAP . '(?:form)?action|\[' . self::GAP . self::ACTION_KEY . self::GAP . '\])';

    /** What a key with no quotes and a value comes after: a bracket or a comma, or it starts its line, whatever is above it. */
    private const ACTION_BEFORE = '(?:[{,(]' . self::GAP . '|\n[ \t]*+)';

    /** The letters of an address on this site, as in OWN_ACTION. */
    private const ACTION_OWN = '[\w./?#=+\~,;@&%-]{0,300}+';

    /**
     * A line of code that says where a form goes, and does not say an address on this site. Where
     * a form goes is: a key named action or formaction that is given a value, in PHP, in Twig or
     * in a script (so setAttribute('action', ...) too), and an action property that is set. The
     * rule is written as what a good one looks like: the address whole and in its quotes, of the
     * letters of OWN_ACTION, with nothing joined on after it and no note before it. So a name, a
     * call, two pieces joined, a gap to fill in, a key that is only a name ({action}) and an
     * address that is added to (.= or +=) are all held.
     *
     * The first piece is where a value is given, the second ends what a good value is, the third
     * is what is held whatever it is given. Not seen: a line that builds the word action,
     * reaches it through another name or through the attribute's own node, puts it in brackets
     * of its own (('action'), {'action'}), hands it over by compact('action') or as a named
     * argument of Twig (action=...), or calls a method of a form class (setAction).
     */
    private const ACTION_SET = '(?:' . self::ACTION_KEY . self::GAP . '(?:=>|[:,])|' . self::ACTION_PROPERTY . self::GAP . '=(?!=)'
        . '|\[' . self::GAP . self::ACTION_KEY . self::GAP . '\]' . self::GAP . ':(?!:)|' . self::ACTION_BEFORE . '(?:form)?action' . self::GAP . ':)'
        . '(?!\s*+(?!.//|.[\w./?#=+\~,;@&%-]{0,300}(?:&#|%(?![0-9a-f]{2})))(?:"' . self::ACTION_OWN . '"|\'' . self::ACTION_OWN . '\'';
    private const ACTION_END = ')\s*+(?:=>|[;:,)\]}]|\z))';
    private const ACTION_HELD = '|' . self::ACTION_PROPERTY . self::GAP . '(?:[-+.*/%|&^]|\?\?|\|\||&&)=|(?:[{,]' . self::GAP . '|\n[ \t]*+)(?:form)?action' . self::GAP . '[,}]';

    /** In PHP a backtick runs a server command and Twig has none, so only a script's backticks are quotes. */
    private const ACTION_AWAY = '~' . self::ACTION_SET . self::ACTION_END . self::ACTION_HELD . '~i';
    private const ACTION_AWAY_SCRIPT = '~' . self::ACTION_SET . '|`' . self::ACTION_OWN . '`' . self::ACTION_END . self::ACTION_HELD . '~i';

    private const REQUEST = ['$_GET', '$_POST', '$_REQUEST', '$_COOKIE', '$_FILES', '$_ENV'];
    private const SERVER = ['PHP_SELF', 'REQUEST_URI', 'QUERY_STRING', 'PATH_INFO', 'HTTP_\w+', 'REDIRECT_\w+', 'PHP_AUTH_\w+', 'CONTENT_TYPE', 'ORIG_PATH_INFO', 'PATH_TRANSLATED', 'argv'];

    /** Functions that give back what they were given, near enough: a value stays unhandled. */
    private const PASSES_ON = [
        'trim', 'ltrim', 'rtrim', 'stripslashes', 'stripcslashes', 'addslashes', 'wp_unslash', 'urldecode', 'rawurldecode',
        'strtolower', 'strtoupper', 'ucfirst', 'ucwords', 'lcfirst', 'mb_strtolower', 'mb_strtoupper', 'sprintf', 'implode', 'join',
        'str_replace', 'str_ireplace', 'substr', 'mb_substr', 'mb_strcut', 'iconv_substr', 'grapheme_substr', 'strval', 'base64_decode', 'html_entity_decode', 'htmlspecialchars_decode',
        'nl2br', 'strrev', 'str_pad', 'array_merge', 'array_values', 'array_map_recursive', 'current', 'end', 'hex2bin',
        'array_shift', 'array_pop', 'explode', 'str_split', 'mb_str_split', 'chunk_split', 'wordwrap',
        'substr_replace', 'strtr', 'strstr', 'stristr', 'strrchr', 'strpbrk', 'mb_strstr', 'mb_stristr', 'mb_strrchr', 'mb_strrichr', 'grapheme_strstr', 'grapheme_stristr', 'mb_convert_case', 'mb_convert_encoding', 'mb_strimwidth',
        'iconv', 'utf8_encode', 'utf8_decode', 'array_unique', 'array_reverse', 'array_slice', 'array_keys', 'array_combine', 'array_pad',
        'array_fill_keys', 'array_flip', 'array_replace', 'array_replace_recursive', 'array_merge_recursive', 'array_column',
        'array_chunk', 'array_diff', 'array_diff_key', 'array_diff_assoc', 'array_diff_ukey', 'array_udiff', 'array_intersect_key', 'array_intersect_ukey',
        'array_splice', 'array_change_key_case', 'key', 'array_key_first', 'array_key_last', 'array_rand', 'json_decode', 'vsprintf', 'print_r', 'var_export', 'serialize', 'str_getcsv',
        'gzinflate', 'gzuncompress', 'gzdecode', 'str_rot13', 'convert_uudecode', 'quoted_printable_decode', 'chop', 'strchr', 'hebrev', 'strtok',
        'pos', 'iterator_to_array', 'array_fill', 'array_count_values', 'str_repeat', 'uniqid', 'unpack', 'mb_ucfirst', 'mb_lcfirst', 'mb_trim',
        'mb_ltrim', 'mb_rtrim', 'mb_convert_kana', 'mb_scrub', 'mb_str_pad', 'iconv_mime_decode', 'iconv_mime_encode', '__', '_x', 'translate', 'wp_slash',
    ];

    /** PHP's own that may or may not leave a value as it was. PHP's others give back something else: a length, a hash, a date. */
    private const MAY_PASS_ON = [
        'preg_replace', 'preg_replace_callback', 'preg_split', 'parse_url', 'dirname', 'min', 'max', 'array_filter', 'array_map',
        'array_reduce', 'call_user_func', 'call_user_func_array', 'addcslashes', 'quotemeta', 'filter_var_array', 'mb_ereg_replace',
        'preg_filter', 'preg_quote', 'mb_eregi_replace', 'mb_split', 'pathinfo', 'date', 'gmdate', 'strftime', 'gmstrftime', 'gzdeflate', 'gzencode', 'gzcompress',
    ];

    /** The name in a mark that stands for more functions than are kept apart. */
    private const MANY = 'many functions';

    /** Of those, the ones that hand it to a function the rules may not know. */
    private const HANDS_ON = ['preg_replace_callback', 'array_map', 'array_reduce', 'call_user_func', 'call_user_func_array'];

    /** Not PHP's own, and known to leave an escape as it is: they add tags or cut words. */
    private const KEEPS_ESCAPES = '/^(?:wpautop|wptexturize|convert_chars|convert_smilies|make_clickable|links_add_target|force_balance_tags|capital_p_dangit|wp_trim_words|wp_html_excerpt|wp_sprintf|wp_basename|(?:un)?trailingslashit|zeroise|number_format_i18n|ent2ncr|antispambot|sanitize_(?:text_field|textarea_field|title|key|email|file_name|html_class|user|mime_type|hex_color|url|sql_orderby)|wc_trim_string)$/';

    /** What a name says for certain: yes or no, or how many. Methods too, with a capital after it: isOpen(). */
    private const ANSWERS = '/^(?:is|has|have|can|count|exists|current_user_can|wp_verify)(?:_|$)|_(?:exists|count)$/';
    private const METHOD_ANSWERS = '/^(?:is|has|can|count)(?:_|[A-Z]|$)/';

    /** What a database is called, or what a query on it gave. */
    private const DATABASES = '/^\$?(?:\w*_)?(?:wpdb|db|dbh|database|pdo|mysqli|conn|connection|stmt|sth|statement|result|resultset)$/i';

    /** A database's own methods: what they give is what it holds, or how many. */
    private const DATABASE = '/^(?:query|exec|execute|insert|update|delete|replace|get_(?:results|var|row|col)|fetch(?:_?(?:all|array|assoc|both|column|field|object|row|one|pairs|col))?|(?:num_?rows|row_?count|affected_?rows|insert_?id|last_?insert_?id))$/';

    /** Functions known to give what the website holds, never what they were asked with. Any other get_, find or load is not trusted. */
    private const FINDS = '/^(?:get_(?:post|posts|pages|page_by_(?:path|title)|the_(?:id|title|excerpt|terms|tags|category|author|author_meta|post_thumbnail|post_thumbnail_url)|post_(?:meta|field|type|types|status|format|ancestors|custom|type_object|thumbnail_id|statuses|mime_type|parent|taxonomies)|children|user_by|userdata|user_meta|users|user_count|term|terms|term_by|term_meta|term_children|category|categories|category_by_slug|cat_id|cat_name|tag|tags|taxonomy|taxonomies|object_taxonomies|role|editable_roles|comment|comments|comment_meta|comment_count|comment_author|metadata|metadata_by_mid|option|site_option|network_option|user_option|theme_mod|transient|site_transient|sites|site|blog_details|blog_option|bloginfo|plugin_data|plugins|post_gallery|attached_media|attachment_fields|registered_nav_menus|nav_menu_locations|field|field_object|sub_field|woocommerce_currency_symbol)|wp_(?:get_(?:nav_menu_items|nav_menu_object|nav_menus|post_terms|post_categories|post_tags|object_terms|post_revision|post_revisions|post_parent_id|attachment_image|attachment_image_src|attachment_image_srcset|attachment_metadata|attachment_caption|theme|themes|current_user|recent_posts|sidebars_widgets|single_post)|cache_get|load_alloptions|count_\w+|nonce_tick)|wc_(?:get_(?:product|products|order|orders|order_statuses|product_terms|product_id_by_sku|order_id_by_order_key|order_item_meta|page_id|coupon_id_by_code|customer_\w+|attribute_taxonomies|attribute_taxonomy))|node_load|user_load|taxonomy_term_load|file_load)$/';

    /** Of those, the ones that give back a default when there is nothing to find, and which argument it is. */
    private const DEFAULTS = ['get_option' => 1, 'get_site_option' => 1, 'get_theme_mod' => 1, 'get_network_option' => 2, 'get_blog_option' => 2];

    /** What undoes an escape: what a value was made safe for before it no longer counts. */
    private const UNDOES = ['html_entity_decode', 'htmlspecialchars_decode', 'urldecode', 'rawurldecode', 'stripslashes', 'stripcslashes', 'wp_unslash', 'base64_decode', 'json_decode', 'quoted_printable_decode', 'hex2bin', 'convert_uudecode', 'str_rot13'];

    /** Where each rule's harm is done, as one letter, for SAFE_FOR. */
    private const PLACE = ['page' => 'p', 'sql' => 's', 'command' => 'c', 'include' => 'i', 'read' => 'r', 'write' => 'w', 'redirect' => 'u'];

    /** Well-known functions and methods, and the places they make a value safe for. The first that fits counts. */
    private const SAFE_FOR = [
        '/^(?:absint|sanitize_(?:key|html_class|hex_color|title)|wp_hash|wp_parse_id_list|wc_string_to_bool)$/' => 'pscirwu',
        '/^(?:(?:raw)?urlencode|sanitize_file_name)$/' => 'psciru',
        '/^basename$/' => 'ir',
        '/^(?:esc_sql|quote|quoteinto|quoteidentifier|quote_identifier|(?:mysqli_|_)?real_escape(?:_string)?|escape_string|pg_escape_\w+|prepare)$/' => 's',
        '/^escapeshell(?:arg|cmd)$/' => 'c',
        '/^(?:html(?:specialchars|entities)|strip_tags|(?:wp_)?json_encode|esc_(?:(?:html|attr)(?:_?_[ex]?)?|js|url|textarea|xml)|wp_kses\w*|wp_strip_all_tags|sanitize_(?:text_field|textarea_field|email|user|option|meta)|wc_(?:clean|esc_json|sanitize_\w+)|e|check_?plain|filter_?xss\w*|escape_?(?:html|js|url|xml|css|attr)\w*|purify|striptags|sanitize)$/' => 'p',
        '/^escape$/' => 'ps',
        '/^(?:wp_validate_redirect|(?:home|site|network_home|network_site|admin|self_admin|network_admin|rest|plugins|content|includes|wp_login|wp_logout|wp_lostpassword|wp_registration)_url|get_(?:home|site|admin|rest|dashboard|avatar|author_posts|header_image)_url|wp_get_attachment(?:_image)?_url|get_(?:the_|post_)?permalink|get_(?:page|post|attachment|category|tag|term|search|feed|comment|comments|day|month|year|edit_post|delete_post|edit_term|edit_user|post_type_archive|author_feed|category_feed)_link)$/' => 'u',
    ];

    /** Functions that put values into an address, and which of their arguments is that address: from the last, where there are fewer. */
    private const ADDRESS = ['add_query_arg' => 2, 'remove_query_arg' => 1, 'wp_nonce_url' => 0];

    /** Functions of an extension this PHP may not have. */
    private const EXTENSION = '/^(?:mb|mysqli|pg|ctype|curl|gmp|openssl|sodium|grapheme|idn|ldap|imap|exif|finfo|posix|pcntl)_/';

    /** A pattern that leaves letters, digits, _ and -, or dots and spaces with them. */
    private const LEAVES = '~^[\'"](\W)\[\^-?(?:[a-z]-[a-z]|[A-Z]-[A-Z]|\d-\d|\\\\[wds.-]|[A-Za-z0-9_ .])*-?\][+*]?\1[iu]*[\'"]$~';

    /**
     * Of what is often called before a check in a try, what does not throw, whatever the one value
     * it is given: strlen() does, for a list, and sanitize_text_field() runs what any plugin added.
     * See calm().
     */
    private const NEVER_THROWS = '/^(?:is_(?:numeric|string|array|int|integer|bool|null|object|float|scalar|iterable|countable|resource)|ctype_(?:alnum|alpha|cntrl|digit|graph|lower|print|punct|space|upper|xdigit)|intval|absint|wp_unslash)$/';

    /** What else such code may hold and still not throw, whatever a visitor sent. No sum: `$_GET['a'] * 2` throws for a list. */
    private const CALM = [
        ';', ',', '(', ')', '{', '}', '[', ']', '!', '=', '?', ':', '<', '>', '.', '@', '"', T_VARIABLE, T_LNUMBER, T_DNUMBER,
        T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_IS_EQUAL, T_IS_NOT_EQUAL,
        T_IS_IDENTICAL, T_IS_NOT_IDENTICAL, T_IS_SMALLER_OR_EQUAL, T_IS_GREATER_OR_EQUAL, T_SPACESHIP, T_BOOLEAN_AND, T_BOOLEAN_OR,
        T_LOGICAL_AND, T_LOGICAL_OR, T_LOGICAL_XOR, T_COALESCE, T_COALESCE_EQUAL, T_CONCAT_EQUAL, T_INT_CAST, T_DOUBLE_CAST, T_BOOL_CAST,
        T_STRING_CAST, T_ARRAY_CAST, T_ARRAY, T_IF, T_ELSE, T_ELSEIF, T_ENDIF, T_WHILE, T_ENDWHILE, T_DO, T_FOR, T_ENDFOR, T_FOREACH,
        T_ENDFOREACH, T_AS, T_SWITCH, T_ENDSWITCH, T_CASE, T_DEFAULT, T_BREAK, T_CONTINUE, T_RETURN, T_EXIT, T_ECHO, T_PRINT, T_UNSET,
        T_GLOBAL, T_STATIC, T_TRY, T_FINALLY, T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO, T_CLOSE_TAG,
    ];

    /** A value given to one of these has been looked at. */
    private const CHECKS = [
        'in_array', 'array_key_exists', 'key_exists', 'preg_match', 'is_numeric', 'is_int', 'filter_var', 'validate_file',
        'ctype_digit', 'ctype_alnum', 'ctype_alpha', 'ctype_xdigit', 'wp_check_filetype', 'wp_check_filetype_and_ext', 'exif_imagetype',
        'getimagesize', 'finfo_file', 'mime_content_type', 'array_search', 'realpath', 'hash_equals',
        'str_starts_with', 'str_ends_with', 'is_email', 'checkdate', 'term_exists', 'post_type_exists', 'taxonomy_exists',
    ];

    /** A function of the site's own that says it checks: check_name, isValid, verifyToken. Not log_invalid. */
    private const OWN_CHECK = '/(?:^|_)(?:is_?)?(?:check|valid|validate|verify|allowed)(?=_|[A-Z]|$)|(?:Check|Valid|Validate|Verify|Allowed)(?=_|[A-Z]|$)/';

    /** What ends the code it stands in: nothing after it sees what a value was there. */
    private const LEAVES_WITH = '/^\\\\?(?:wp_die|wp_send_json(?:_success|_error)?|wp_nonce_ays|drupal_exit)$/i';

    /** A pattern that finds what is wrong, a letter that must not be there. Any other counts as one that finds what is right; how good it is is not judged. */
    private const FINDS_WRONG = '~^[\'"](\W)\[\^[^\]]+\][+*]?\1[a-z]*[\'"]$~i';
    private const EQUALS = [T_IS_IDENTICAL, T_IS_EQUAL, T_IS_NOT_IDENTICAL, T_IS_NOT_EQUAL];

    /** Functions that call another one, and which of their arguments names it. */
    private const CALLERS = ['call_user_func' => 0, 'call_user_func_array' => 0, 'forward_static_call' => 0, 'forward_static_call_array' => 0,
        'array_map' => 0, 'array_filter' => 1, 'array_reduce' => 1, 'array_walk' => 1, 'array_walk_recursive' => 1, 'iterator_apply' => 1,
        'usort' => 1, 'uasort' => 1, 'uksort' => 1, 'preg_replace_callback' => 1, 'preg_replace_callback_array' => 0, 'register_shutdown_function' => 0,
        'register_tick_function' => 0, 'set_error_handler' => 0, 'set_exception_handler' => 0, 'spl_autoload_register' => 0, 'ob_start' => 0,
        'header_register_callback' => 0, 'fromcallable' => 0, 'reflectionfunction' => 0, 'add_action' => 1, 'add_filter' => 1];
    private const COMMANDS = ['system', 'exec', 'shell_exec', 'passthru', 'popen', 'proc_open', 'pcntl_exec'];
    private const DECODERS = '/^(?:base64_decode|gzinflate|gzuncompress|gzdecode|str_rot13|hex2bin|convert_uudecode)$/i';
    private const SQL = '/\b(?:select\s.+\sfrom|insert\s+into|update\s+\S+\s+set|delete\s+from|replace\s+into|(?:drop|alter|truncate)\s+table|where\s|order\s+by|union\s+(?:all\s+)?select)/is';
    private const SQL_METHODS = ['query', 'exec', 'prepare', 'multi_query', 'real_query', 'get_results', 'get_var', 'get_row', 'get_col', 'fetchall', 'fetchrow', 'fetchone', 'fetchcol', 'executequery', 'executestatement'];

    /**
     * What a change adds that the rules refuse, and what was there before it that they would.
     *
     * @param list<FileDiff> $diffs
     * @return list<array{path: string, kind: string, status: string, line: ?int, message: string}>
     */
    public static function check(Stage $stage, array $diffs): array
    {
        $results = [];

        foreach ($diffs as $diff) {
            if ($diff->operation === FileDiff::DELETE || $diff->isBinary || !self::reads($diff->path)) {
                continue;
            }

            $staged = (string) $stage->readStaged($diff->path);
            $live = $diff->operation === FileDiff::ADD ? '' : (string) $stage->readLive($diff->path);
            $long = SyntaxCheck::kindOf($diff->path) === 'js' ? self::longLine($staged, $live) : 0;

            if ($long > 0) {
                $results[] = ['path' => $diff->path, 'kind' => self::UNREAD_KIND, 'status' => SyntaxCheck::CAUTION, 'line' => $long, 'message' => self::UNREAD];
            }

            // A website may read "<?" as the start of code where this PHP does not.
            $short = SyntaxCheck::kindOf($diff->path) === 'php' && !ini_get('short_open_tag') ? self::addedShortTag($staged, $live) : 0;

            if ($short > 0) {
                $results[] = ['path' => $diff->path, 'kind' => self::KIND, 'status' => SyntaxCheck::FAILED, 'line' => $short, 'message' => self::SHORT_TAG];
            }

            $now = self::all($diff->path, $staged);

            if ($now === []) {
                continue;
            }

            foreach (self::added($now, self::all($diff->path, $live), SyntaxCheck::kindOf($diff->path) === 'php') as $finding) {
                // What the rules were not sure of before the change is no news about it.
                if (!$finding['sure'] && !$finding['new']) {
                    continue;
                }

                $results[] = [
                    'path' => $diff->path,
                    'kind' => $finding['sure'] ? self::KIND : self::UNSURE,
                    'status' => $finding['new'] && $finding['sure'] ? SyntaxCheck::FAILED : SyntaxCheck::CAUTION,
                    'line' => $finding['line'],
                    'message' => $finding['message'],
                ];
            }
        }

        return $results;
    }

    /** Whether the rules read this kind of file. */
    public static function reads(string $path): bool
    {
        return in_array(SyntaxCheck::kindOf($path), ['php', 'js', 'twig'], true);
    }

    /**
     * Whether the rules read all of this file, and there is nothing in it they know of. check()
     * says nothing of a fault that was there before and that the change leaves alone, nor of an
     * old line in a script that is too long to read: its silence is not this answer. Nor does it
     * read the HTML of a PHP or Twig file, so one that holds any of MARKUP_SCRIPT is not cleared,
     * nor one with a form it cannot read whole, nor one of any kind with a line of ACTION_AWAY.
     * A script is not cleared either when a form written out in it cannot be read whole.
     */
    public static function clears(string $path, string $code): bool
    {
        if (!self::reads($path)) {
            return false;
        }

        if (SyntaxCheck::kindOf($path) === 'js') {
            return preg_match(self::ACTION_AWAY_SCRIPT, $code) === 0 && preg_match(self::FORM_UNREAD_SCRIPT, $code) === 0
                && self::longLine($code, '') === 0 && self::findings($path, $code) === [];
        }

        // As a browser reads it: "&#58" is a colon with or without its semicolon.
        $html = preg_replace('/&#(x[0-9a-f]++|[0-9]++);?/i', '&#$1;', $code);

        if ($html === null) {
            return false;
        }

        foreach ([$code, html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8')] as $text) {
            if (preg_match(self::MARKUP_SCRIPT, $text) !== 0 || preg_match(self::FORM_UNREAD, $text) !== 0 || preg_match(self::ACTION_AWAY, $text) !== 0) {
                return false;
            }
        }

        return self::all($path, $code) === [];
    }

    /**
     * The findings of the rules that follow a visitor's values, and with them those of built().
     * A line the first already refuse is not named twice.
     *
     * @return list<array{rule: string, line: int, message: string, code: string, from: string, sure: bool}>
     */
    private static function all(string $path, string $code): array
    {
        $found = self::findings($path, $code);

        if (SyntaxCheck::kindOf($path) !== 'php') {
            return $found;
        }

        $refused = [];

        foreach ($found as $one) {
            if ($one['sure'] && in_array($one['rule'], ['eval', 'command', 'hidden'], true)) {
                $refused[$one['line']] = true;
            }
        }

        return array_merge($found, array_values(array_filter(self::built($code), static fn (array $one): bool => !isset($refused[$one['line']]))));
    }

    /**
     * Every eval, assert of text, create_function and server command that is not made of fixed
     * text, wherever its value comes from. Following a value can be fooled; a website's own
     * code has next to no reason to make up what it runs.
     *
     * @return list<array{rule: string, line: int, message: string, code: string, from: string, sure: bool}>
     */
    public static function built(string $code): array
    {
        $tokens = array_values(array_filter(\PhpToken::tokenize($code), static fn (\PhpToken $t): bool => !$t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML])));
        $found = [];
        $count = count($tokens);
        $add = static function (int $from, int $to) use (&$found, $tokens): void {
            $text = implode(' ', array_map(static fn (\PhpToken $t): string => $t->text, array_slice($tokens, $from, $to - $from + 1)));
            $found[] = ['rule' => 'built', 'line' => $tokens[$from]->line, 'message' => self::MESSAGES['built'], 'code' => $text, 'from' => '', 'sure' => true];
        };

        for ($at = 0; $at < $count; $at++) {
            $token = $tokens[$at];

            if ($token->is('`')) {
                $fixed = true;

                for ($end = $at + 1; $end < $count && !$tokens[$end]->is('`'); $end++) {
                    $fixed = $fixed && $tokens[$end]->is(T_ENCAPSED_AND_WHITESPACE);
                }

                if (!$fixed) {
                    $add($at, $end);
                }

                $at = $end;

                continue;
            }

            // 'system'($x), and call_user_func('system', $x): the name is text, and is run all the same.
            if ($token->is(T_CONSTANT_ENCAPSED_STRING) && self::runs(trim($token->text, "'\""))) {
                for ($open = $at + 1; ($tokens[$open] ?? null)?->is(')') === true; $open++);

                $called = ($tokens[$open] ?? null)?->is('(') === true;
                $caller = $called ? null : self::caller($tokens, $at);

                if ($caller !== null || ($called && !self::fixedText(array_slice($tokens, $open + 1, self::closing($tokens, $open) - $open - 1)))) {
                    $add($caller ?? $at, min($count - 1, self::closing($tokens, $caller === null ? $open : $caller + 1)));
                }

                continue;
            }

            $name = strtolower(ltrim($token->text, '\\'));
            $runs = $token->is(T_EVAL) || ($token->is([T_STRING, T_NAME_FULLY_QUALIFIED])
                && (in_array($name, self::COMMANDS, true) || $name === 'assert' || $name === 'create_function')
                && ($tokens[$at - 1] ?? null)?->is([T_FUNCTION, T_NEW, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON]) !== true);

            if (!$runs || ($tokens[$at + 1] ?? null)?->is('(') !== true) {
                continue;
            }

            $args = self::arguments($tokens, $at + 1);
            $run = $args[$name === 'create_function' ? 1 : 0] ?? [];

            if ($run !== [] && !self::fixedText($run) && ($name !== 'assert' || self::couldBeText($run))) {
                $add($at, min($count - 1, self::closing($tokens, $at + 1)));
            }
        }

        return $found;
    }

    /** Is this the name of a function that runs a server command or code made from text? */
    private static function runs(string $name): bool
    {
        return in_array(strtolower(ltrim($name, '\\')), [...self::COMMANDS, 'assert', 'create_function'], true);
    }

    /**
     * The call this text names the function for, or null when it is there as plain words.
     *
     * @param list<\PhpToken> $tokens
     */
    private static function caller(array $tokens, int $at): ?int
    {
        $named = ($tokens[$at - 1] ?? null)?->is(':') === true && ($tokens[$at - 2] ?? null)?->is(T_STRING) === true;

        for ($i = $at - 1, $deep = 0, $commas = 0; $i > 0; $i--) {
            $token = $tokens[$i];

            if ($token->is([';', '{', '}'])) {
                return null;
            }

            if ($token->is([')', ']'])) {
                $deep++;
            } elseif ($token->is(['(', '[', T_ATTRIBUTE]) && $deep > 0) {
                $deep--;
            } elseif ($token->is(',') && $deep === 0) {
                $commas++;
            } elseif ($token->is('[')) {
                // Inside a list, only the one that maps patterns to functions names any.
                $commas = 0;
                $list = true;
            } elseif ($token->is('(')) {
                $name = strtolower(ltrim($tokens[$i - 1]->text, '\\'));

                if (!$tokens[$i - 1]->is([T_STRING, T_NAME_FULLY_QUALIFIED])) {
                    if ($commas > 0) {
                        return null;
                    }

                    // Brackets around the name alone.
                    continue;
                }

                $place = self::CALLERS[$name] ?? null;

                return $place !== null && ($named || $commas === $place) && (!isset($list) || $name === 'preg_replace_callback_array') ? $i - 1 : null;
            }
        }

        return null;
    }

    /**
     * Fixed text, joined to nothing but more of it, numbers and arguments that escapeshellarg()
     * has quoted. It has to start with the text, which is what names the command.
     *
     * @param list<\PhpToken> $tokens
     */
    private static function fixedText(array $tokens): bool
    {
        for ($i = 0, $count = count($tokens); $i < $count; $i++) {
            $token = $tokens[$i];

            if ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_START_HEREDOC, T_END_HEREDOC, T_LNUMBER, T_DIR, T_ARRAY, '.', ',', '(', ')', '[', ']'])) {
                continue;
            }

            if ($i > 0 && $token->is(T_INT_CAST)) {
                $i = self::afterValue($tokens, $i + 1) - 1;
            } elseif ($i > 0 && strtolower(ltrim($token->text, '\\')) === 'escapeshellarg') {
                $i = self::closing($tokens, $i + 1);
            } else {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether assert() may be given text here, which older PHP runs as code. A comparison or a
     * yes-or-no call is not text.
     *
     * @param list<\PhpToken> $tokens
     */
    private static function couldBeText(array $tokens): bool
    {
        foreach ($tokens as $token) {
            if ($token->is([T_IS_EQUAL, T_IS_NOT_EQUAL, T_IS_IDENTICAL, T_IS_NOT_IDENTICAL, T_IS_SMALLER_OR_EQUAL, T_IS_GREATER_OR_EQUAL, T_BOOLEAN_AND, T_BOOLEAN_OR, T_INSTANCEOF, '<', '>', '!'])) {
                return false;
            }
        }

        $first = strtolower(ltrim($tokens[0]->text, '\\'));

        return $tokens[0]->is([T_VARIABLE, T_CONSTANT_ENCAPSED_STRING, T_START_HEREDOC, '"'])
            || self::passesOn($first) || preg_match(self::DECODERS, $first) === 1;
    }

    /**
     * The findings that are not in the live file, word for word. One that takes the place of an
     * old one, by the same rule and with the same values, is that old line edited: not new. A
     * visitor's value that the old one did not have makes it new; one that is gone does not. One
     * the rules were not sure of never answers for one they are.
     *
     * @param list<array{rule: string, line: int, message: string, code: string, from: string, sure: bool}> $now
     * @param list<array{rule: string, line: int, message: string, code: string, from: string, sure: bool}> $before
     * @return list<array{rule: string, line: int, message: string, code: string, from: string, sure: bool, new: bool}>
     */
    public static function added(array $now, array $before, bool $php = true): array
    {
        // A script's values are known by the words that set them, which any tidying up changes.
        $whole = static fn (array $f): string => $f['rule'] . (int) $f['sure'] . "\0" . $f['code'] . ($php ? "\0" . $f['from'] : '');
        $had = array_map($whole, $before);

        foreach ($now as $at => $finding) {
            $same = array_search($whole($finding), $had, true);

            if ($same !== false) {
                unset($had[$same], $before[$same], $now[$at]);
            }
        }

        $had = array_map(static fn (array $f): string => self::values($f, $php), $before);
        $new = [];
        // The one with most sources chooses first: fewest old ones have them all.
        $order = array_map(static fn (array $f): int => substr_count($f['from'], "\0"), $now);
        arsort($order);

        foreach (array_keys($order) as $index) {
            $edited = null;
            $least = PHP_INT_MAX;

            foreach (array_keys($had, self::values($now[$index], $php), true) as $at) {
                $from = explode("\0", $before[$at]['from']);

                if (count($from) < $least && array_diff(explode("\0", $now[$index]['from']), $from, ['']) === []) {
                    [$edited, $least] = [$at, count($from)];
                }
            }

            if ($edited !== null) {
                unset($had[$edited]);
            }

            $new[$index] = $edited === null;
        }

        $out = [];

        foreach ($now as $index => $finding) {
            $out[] = $finding + ['new' => $new[$index]];
        }

        return $out;
    }

    /** The rule and the values of a finding, without the fixed words around them. */
    private static function values(array $finding, bool $php): string
    {
        if ($php) {
            // A PHP name may hold any byte from 0x80 up, so \w alone would cut `$café` short.
            preg_match_all('/\$[\w\x80-\xff]+(?:\s*\[[^\]]*\])*/', $finding['code'], $names);
        } else {
            // The fixed words go; the name of a value asked for, .get('q'), stays.
            $code = (string) preg_replace('/\(\s*("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\')(*SKIP)(*FAIL)|(?1)/', '', $finding['code']);
            preg_match_all('/"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|[A-Za-z_$][\w$.]*/', $code, $names);
        }

        $names = array_unique(array_map(static fn (string $name): string => trim((string) preg_replace('/\s+/', '', $name), '\'"'), $names[0]));
        sort($names);

        // With no value in it, only the very same code is the same finding.
        return $finding['rule'] . (int) $finding['sure'] . "\0" . ($names === [] && $finding['from'] === '' ? $finding['code'] : implode(' ', $names));
    }

    private const SHORT_TAG = 'It starts PHP with the short tag "<?", which these checks cannot read here. Write "<?php" instead.';

    /**
     * The line of the first piece of code in short tags that the change adds or alters, or 0. The
     * code is compared, not the number of tags: new code can go inside a tag that is there already.
     */
    public static function addedShortTag(string $now, string $before): int
    {
        // With short tags on, "<?php:" is the short tag and a label: only a real opening is let by.
        $short = '/<\?(?!php(?:\s|$)|=|xml(?:\s+version\s*=|-stylesheet\s)).*?(?:\?>|$(?!.|\n))/is';
        preg_match_all($short, $before, $had);
        preg_match_all($short, $now, $has, PREG_OFFSET_CAPTURE);

        foreach ($has[0] as [$code, $at]) {
            $known = array_search($code, $had[0], true);

            if ($known === false) {
                return substr_count(substr($now, 0, $at), "\n") + 1;
            }

            unset($had[0][$known]);
        }

        return 0;
    }

    /** The first line the change adds that is too long to be read, as in a minified script; 0 for none. */
    private static function longLine(string $now, string $before): int
    {
        $had = array_flip(array_filter(explode("\n", $before), static fn (string $line): bool => strlen($line) > self::LONG));

        foreach (explode("\n", $now) as $at => $line) {
            if (strlen($line) > self::LONG && !isset($had[$line])) {
                return $at + 1;
            }
        }

        return 0;
    }

    /** A line of a script longer than this is not read: a minified file is one long line. */
    private const LONG = 1000;
    private const UNREAD = 'This script has a very long line, as minified scripts do. The security rules do not read those, so publish it only if you know where it came from.';

    /**
     * Everything the rules find in one file.
     *
     * @return list<array{rule: string, line: int, message: string, code: string, from: string, sure: bool}>
     */
    public static function findings(string $path, string $code): array
    {
        if ($code === '') {
            return [];
        }

        return match (SyntaxCheck::kindOf($path)) {
            'php' => (new self())->php($code),
            'js' => self::js($code),
            'twig' => self::twig($code),
            default => [],
        };
    }

    // ------------------------------------------------------------------ php --

    /** @var list<array{rule: string, line: int, message: string, code: string, from: string, sure: bool}> */
    private array $found = [];

    /**
     * The unhandled variables of this function: whether each holds SQL, and what a visitor sends
     * that is in it, as together() gives it.
     *
     * @var array<string, array{bool, string}>
     */
    private array $dirty = [];

    /**
     * The values that the if being read looks at and that have not passed its check, by where that
     * is so: in the branch it opens, and past it. For each its variable, what it holds there, and
     * what it holds where it did pass, null for nothing.
     *
     * @var array{then: array<string, array{string, array{bool, string}, array{bool, string}|null}>, else: array<string, array{string, array{bool, string}, array{bool, string}|null}>}
     */
    private array $failed = self::NONE;
    private const NONE = ['then' => [], 'else' => []];

    /** Whether the brackets being read end with a return, an exit or the like, whichever way they are gone through. */
    private bool $leaves = false;

    /** @var array<string, true> Request values of this function that a check has read. */
    private array $checked = [];

    /** @var array<string, true> Variables of this function that were given the words of a query. */
    private array $queries = [];

    /** @var array<string, array<string, true>> Variables with a part of their own in $dirty, and those by a fixed key: `$a['b']`, `$a->b`. */
    private array $parted = [];

    /** What the file's own functions do; null when the file has none, or reads nothing a visitor sends. */
    private ?FileFunctions $own = null;

    /** @var array{catches: array<string, true>, functions: array<string, true>, space: bool} What some names mean in this file, see meanings(). */
    private array $names = ['catches' => [], 'functions' => [], 'space' => true];

    /** Whether this reading only learns what one of them does with what it is given. */
    private bool $learning = false;

    /** Whether the function being learnt is read, not one without a name inside it. */
    private bool $inside = false;

    /** @var array{gives: array<string, true>, puts: array<string, array{string, string}>} What it does, as far as it has been read. */
    private array $does = FileFunctions::NOTHING;

    /** How many brackets deep taken() is, and how far it goes: real code writes no more, and without a limit it could take all the memory. */
    private int $deep = 0;
    private const DEEPEST = 200;

    /** The class of the function being read, '' for none. */
    private string $class = '';

    /** @var array<string, list<string>> What each call in the statement being read gives back. */
    private array $calls = [];

    /**
     * An if with an else still to be read: what was unhandled before it, what was at the end of
     * its branches so far, whether the branch being read is a plain else, the last, and whether
     * every one so far leaves.
     *
     * @var array{array<string, array{bool, string}>, ?array<string, array{bool, string}>, bool, bool}|null
     */
    private ?array $chain = null;

    /**
     * The open brackets: whether each is a function's, what was unhandled and checked before it,
     * the if it is a later branch of, the condition it stands under, what else is this
     * function's, what a check failed on, and whether something has left it early (a break).
     * Of a try: whether nothing past it runs once it threw. Then which of these is the
     * innermost try, -1 for none, and whether that one catches everything.
     *
     * @var list<array{bool, array<string, array{bool, string}>, array<string, true>, ?array, string, array{array<string, true>, array<string, array<string, true>>, bool, string, bool}, array{then: array, else: array}, 7?: true, 8?: true, 9?: int, 10?: true}>
     */
    private array $blocks = [];

    /** @return list<array{rule: string, line: int, message: string, code: string, from: string, sure: bool}> */
    private function php(string $code): array
    {
        $all = array_values(array_filter(\PhpToken::tokenize($code), static fn (\PhpToken $t): bool => !$t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML])));

        $this->names = preg_match('/\btry\s*\{/i', $code) === 1 ? self::meanings($all) : $this->names;

        // First what the file's own functions do, then what is given to them.
        if (preg_match('/\bfunction\s+&?\s*\w/i', $code) === 1 && preg_match('~\$_(?:GET|POST|REQUEST|COOKIE|FILES|SERVER|ENV)\b|php://input|filter_input|getallheaders|apache_request_headers|getenv|\$GLOBALS~i', $code) === 1) {
            $this->own = FileFunctions::of($all, function (FileFunctions $own, string $name): array {
                $first = new self();
                [$first->own, $first->names] = [$own, $this->names];

                return $first->learn($name);
            });
        }

        return $this->read($all);
    }

    /**
     * @param list<\PhpToken> $all
     * @return list<array{rule: string, line: int, message: string, code: string, from: string, sure: bool}>
     */
    private function read(array $all): array
    {
        $statement = [];
        $quoted = false;
        $function = false;
        $class = '';
        $shuts = null;

        foreach ($all as $token) {
            // One sign of quoted text, such as the comma in "$a,$b", is not PHP's own comma.
            if ($token->is(T_ENCAPSED_AND_WHITESPACE) && strlen($token->text) === 1) {
                $token->text .= ' ';
            }
        }

        $all = Branches::written($all);

        foreach ($all as $at => $token) {
            if ($token->is(['"', '`', T_START_HEREDOC, T_END_HEREDOC])) {
                $quoted = $token->is(['"', '`']) ? !$quoted : $token->is(T_START_HEREDOC);
            }

            if (!$quoted && $token->is([';', '{', '}', T_OPEN_TAG, T_CLOSE_TAG])) {
                $over = $token->is([';', T_CLOSE_TAG]);

                if (($over || $function) && ($statement[0] ?? null)?->is(T_IF) === true) {
                    // `if ($a) $x = 1;`, a branch without brackets, also with a function in it.
                    $this->chain = [$this->dirty, null, false, false];
                }

                $other = $this->statement($statement);
                $this->mayThrow($statement);
                $under = implode('', array_map(static fn (\PhpToken $t): string => $t->text, $statement));
                $statement = [];
                $next = array_slice($all, $at + 1, 2);

                if ($token->is('{')) {
                    $before = $other === null ? $this->dirty : $this->either($this->dirty, $other);
                    $this->blocks[] = [$function, $before, $this->checked, $this->chain, $under, [$this->queries, $this->parted, $this->inside, $this->class, $this->leaves], $this->failed];
                    $this->chain = null;
                    $this->leaves = false;

                    $block = count($this->blocks) - 1;
                    $this->blocks[$block][9] = $under === 'try' ? $block : ($function ? -1 : ($this->blocks[$block - 1][9] ?? -1));

                    if ($under === 'try' && self::catchesLeave($all, $at, $shuts ??= self::shuts($all))) {
                        $this->blocks[$block][8] = true;
                    }

                    if ($under === 'try' && $this->catchesAll($all, $at, $shuts)) {
                        $this->blocks[$block][10] = true;
                    }

                    if ($function) {
                        $this->dirty = $this->checked = $this->queries = $this->parted = [];
                        [$function, $this->inside, $this->class] = [false, false, $class];
                    } else {
                        $this->dirty = $this->unpassed($this->dirty, $this->failed['then']);
                    }
                } elseif ($token->is('}') && $this->blocks !== []) {
                    [$own, $dirty, $checked, $chain, $under, $around, $this->failed] = array_pop($this->blocks);

                    if ($own) {
                        [$this->dirty, $this->checked, $this->chain] = [$dirty, $checked, $chain];
                        [$this->queries, $this->parted, $this->inside, $this->class, $this->leaves] = $around;
                    } else {
                        $left = $this->leaves;
                        $this->leaves = $around[4] || ($left && $under === '');

                        if ($left) {
                            $this->dirty = $this->passed($this->dirty, $this->failed['then']);
                        }

                        // `if (isset($_GET['a'])) { ... }` that checks it: past it, there is none, or it was checked.
                        $asked = self::asked($under);
                        $this->checked = $checked + ($asked !== '' && isset($this->checked[$asked]) ? [$asked => true] : []);
                        // Past a try, the values that made it throw are those of its catch.
                        $start = preg_match('/^(?:try$|catch\(|finally$)/', $under) === 1 ? $dirty : $this->unpassed($dirty, $this->failed['else']);
                        $this->endBranch([$start, $chain[1] ?? null, $under === 'else', $left && ($chain[3] ?? true)], $under, $next);
                    }
                } elseif ($over) {
                    $function = false;

                    if ($this->chain !== null) {
                        $this->endBranch($this->chain, $under, $next);
                    }
                }

                continue;
            }

            if (!$quoted && $token->is(':') && self::labels($statement)) {
                // `case 'a': if (...)` is that if, not a part of the case.
                $this->simple($statement);
                $statement = [];

                continue;
            }

            if (!$quoted && $token->is(T_FUNCTION)) {
                $function = true;
                $class = $this->own?->classes[spl_object_id($token)] ?? '';
            }

            $statement[] = $token;
        }

        $this->statement($statement);

        return $this->found;
    }

    /**
     * A branch ends. The next one starts as this one did; after the last, a variable is unhandled
     * when any of them left it so, or none of them ran.
     *
     * @param array{array<string, array{bool, string}>, ?array<string, array{bool, string}>, bool, bool} $chain
     * @param list<\PhpToken> $next the two tokens after it
     */
    private function endBranch(array $chain, string $under, array $next): void
    {
        [$start, $ends, $last, $left] = $chain;
        $ends = $ends === null ? $this->dirty : $this->either($ends, $this->dirty);
        $this->chain = null;

        // `if (empty($p)) { $p = 'home'; }` does not make every other $p safe. An else that also
        // makes it safe does, and so does `if ($p) { $p = intval($p); }`: past it, $p is empty.
        // Nothing else may decide: not `if ($p && $a)`, and not `if ($p) if ($a)`.
        $asked = self::asked($under);

        if ($asked !== '') {
            $start = $this->looked($start, (string) strtok($asked, '[-'), $asked);
        }

        if (($next[0] ?? null)?->is([T_ELSE, T_ELSEIF]) === true) {
            $this->chain = [$start, $ends, $next[0]->is(T_ELSE) && ($next[1] ?? null)?->is(T_IF) !== true, $left];
            $this->dirty = $start;

            return;
        }

        $this->dirty = $last ? $ends : $this->either($ends, $start);
        $this->leaves = $this->leaves || ($last && $left);
    }

    /** What an if asks about, when it is only whether that is there: `$p` of `if (!empty($p))`; else ''. */
    private static function asked(string $under): string
    {
        return preg_match('/^if\((?|(\$\w+(?:\[[^\]$]*\])*)|(?:isset|!empty)\((\$\w+(?:\[[^\]$]*\])*)\))\)(?::?\1=|:?$)/', $under, $asked) === 1
            ? str_replace('"', "'", $asked[1]) : '';
    }

    /**
     * What a statement does. `if ($a) $x = 1;` is read as `if ($a) { $x = 1; }` is, first what it
     * asks and then its branch.
     *
     * @param list<\PhpToken> $tokens
     * @return array<string, array{bool, string}>|null where the branch is an if or a loop of its
     *     own, whose brackets are still to come: what is unhandled when the first if does not hold
     */
    private function statement(array $tokens): ?array
    {
        if ($tokens === []) {
            return null;
        }

        $open = self::asks($tokens);
        $at = $open > 0 ? self::closing($tokens, $open) + 1 : ($tokens[0]->is(T_ELSE) ? 1 : 0);

        if ($at === 0 || !isset($tokens[$at]) || $tokens[$at]->is(':')) {
            $this->simple($tokens);

            if (self::leaves($tokens)) {
                $this->leaves = true;
                $this->jumps($tokens[0], []);
            }

            return null;
        }

        $this->simple(array_slice($tokens, 0, $at));
        [$failed, $branch] = [$this->failed, array_slice($tokens, $at)];
        [$start, $ends, $last, $left] = $tokens[0]->is(T_IF) || $this->chain === null ? [[], null, false, true] : $this->chain;
        $start = $open > 0 ? $this->unpassed($this->dirty, $failed['else']) : $start;
        $leaves = self::leaves($branch);
        $this->chain = null;
        $this->dirty = $this->unpassed($this->dirty, $failed['then']);
        $this->simple($branch);
        $this->chain = [$start, $ends, $last, $left && $leaves];

        if ($leaves) {
            $this->jumps($branch[0], $failed['then']);
            $this->dirty = $this->passed($this->dirty, $failed['then']);
        }

        if ($branch[0]->is([T_IF, T_FOREACH, T_FOR, T_WHILE, T_DO, T_SWITCH, T_TRY])) {
            return $start;
        }

        $this->failed = $failed;

        return null;
    }

    /** Whether nothing that stands after a statement runs once it has: a return, an exit, the next round of a loop. */
    private static function leaves(array $tokens): bool
    {
        return $tokens[0]->is([T_RETURN, T_EXIT, T_THROW, T_CONTINUE, T_BREAK, T_GOTO])
            || (($tokens[1] ?? null)?->is('(') === true && preg_match(self::LEAVES_WITH, $tokens[0]->text) === 1);
    }

    /**
     * A break or continue goes on past the loop it is in, and a throw in the catch: a value that
     * did not pass its check has not passed it there either.
     *
     * @param array<string, array{string, array{bool, string}, array{bool, string}|null}> $failed
     */
    private function jumps(\PhpToken $by, array $failed): void
    {
        $to = $by->is(T_THROW) ? '/^try$/' : ($by->is([T_BREAK, T_CONTINUE]) ? '/(?:^|\)|else)(?:do$|(?:foreach|for|while|switch)\()/' : '');

        for ($block = count($this->blocks) - 1; $to !== '' && $block >= 0 && !$this->blocks[$block][0]; $block--) {
            if (preg_match($to, $this->blocks[$block][4]) === 1) {
                $this->blocks[$block][7] = true;
                $this->blocks[$block][6]['else'] = array_filter($failed, fn (array $one, string $text): bool => ($this->dirty[$text] ?? null) === $one[1], ARRAY_FILTER_USE_BOTH)
                    + $this->blocks[$block][6]['else'];

                return;
            }

            $failed += $this->blocks[$block][6]['then'];
        }
    }

    /**
     * Anything a try calls may throw, and what comes after it in the try has then not run: a check
     * there says nothing past the try, unless every catch leaves.
     *
     * @param list<\PhpToken> $tokens
     */
    private function mayThrow(array $tokens): void
    {
        $tries = [];

        // What an inner try does not catch goes on to the one around it.
        for ($block = $this->blocks[count($this->blocks) - 1][9] ?? -1; $block >= 0; $block = $this->blocks[$block - 1][9] ?? -1) {
            if (!isset($this->blocks[$block][7]) && !isset($this->blocks[$block][8])) {
                $tries[] = $block;
            }

            if (isset($this->blocks[$block][10])) {
                break;
            }
        }

        if ($tries !== [] && !$this->calm($tokens)) {
            foreach ($tries as $block) {
                $this->blocks[$block][7] = true;
            }
        }
    }

    /**
     * Whether code cannot throw, whatever a visitor sent. Only what is known here counts: values,
     * comparisons, isset() and a few functions. Anything else may.
     *
     * @param list<\PhpToken> $tokens
     */
    private function calm(array $tokens): bool
    {
        // `catch (A | B $e)` is no sum.
        for ($i = ($tokens[0] ?? null)?->is(T_CATCH) === true ? count($tokens) : 0, $count = count($tokens); $i < $count; $i++) {
            $token = $tokens[$i];
            [$before, $next] = [$tokens[$i - 1] ?? null, $tokens[$i + 1] ?? null];

            if ($token->is(T_VARIABLE) && $next?->is('[') === true) {
                // $_GET['a'] is there or is not; $_GET['a']['b'] and $a['b'] throw where a is text.
                if (
                    preg_match('/^\$_(?:GET|POST|REQUEST|COOKIE|FILES|SERVER|ENV)$/', $token->text) !== 1 || ($tokens[$i + 2] ?? null)?->is([T_CONSTANT_ENCAPSED_STRING, T_LNUMBER]) !== true
                    || ($tokens[$i + 3] ?? null)?->is(']') !== true || ($tokens[$i + 4] ?? null)?->is('[') === true
                ) {
                    return false;
                }

                $i += 3;
            } elseif ($token->is([T_ISSET, T_EMPTY])) {
                for ($i += 2; isset($tokens[$i]) && !$tokens[$i]->is(')'); $i++) {
                    // Not isset($a[$b]): that throws where b is a list.
                    if (!$tokens[$i]->is([T_VARIABLE, '[', ']', ',', T_CONSTANT_ENCAPSED_STRING, T_LNUMBER]) || ($tokens[$i]->is(T_VARIABLE) && $tokens[$i - 1]->is('['))) {
                        return false;
                    }
                }
            } elseif ($token->is('(') && $before?->is(T_EXIT) === true) {
                // exit($a) throws where a is a list, since PHP 8.4.
                if ($next?->is(')') !== true && ($next?->is([T_CONSTANT_ENCAPSED_STRING, T_LNUMBER]) !== true || ($tokens[$i + 2] ?? null)?->is(')') !== true)) {
                    return false;
                }
            } elseif ($token->is('(') && $before?->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_VARIABLE, T_CONSTANT_ENCAPSED_STRING, '"', ')', ']', '}']) === true) {
                if (!$this->neverThrows($tokens, $i)) {
                    return false;
                }
            } elseif (!$token->is(self::CALM) || ($token->is('[') && $before?->is([T_STRING, T_CONSTANT_ENCAPSED_STRING, '"', ')', ']', '}']) === true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the call whose bracket opens here is of one of those functions, by a name that means
     * PHP's or WordPress's own in this file, and with the one value it takes.
     *
     * @param list<\PhpToken> $tokens
     */
    private function neverThrows(array $tokens, int $open): bool
    {
        $name = strtolower($tokens[$open - 1]->text);

        if (
            preg_match(self::NEVER_THROWS, ltrim($name, '\\')) !== 1 || isset($this->own?->written[ltrim($name, '\\')])
            || ($name[0] !== '\\' && ($this->names['space'] || isset($this->names['functions'][$name])))
        ) {
            return false;
        }

        // None, or one by its name.
        if (($tokens[$open + 1] ?? null)?->is(')') === true || ($tokens[$open + 2] ?? null)?->is(':') === true) {
            return false;
        }

        // A value this long is not looked through: calls in calls would be read again and again.
        for ($i = $open + 1, $depth = 0, $end = min(count($tokens), $open + 500); $i < $end && $depth >= 0; $i++) {
            if ($depth === 0 && $tokens[$i]->is(',')) {
                return false;
            }

            $depth += $tokens[$i]->is(['(', '[']) ? 1 : ($tokens[$i]->is([')', ']']) ? -1 : 0);
        }

        return $depth < 0;
    }

    /**
     * Whether nothing a try throws goes past its catches: one of them takes every Throwable.
     *
     * @param list<\PhpToken> $all
     * @param array<int, int>  $shuts see shuts()
     */
    private function catchesAll(array $all, int $at, array $shuts): bool
    {
        for ($end = $shuts[$at] ?? count($all); ($all[$end + 1] ?? null)?->is(T_CATCH) === true; $end = $shuts[$i + 1] ?? count($all)) {
            for ($i = $end + 3; isset($all[$i]) && !$all[$i]->is(')'); $i++) {
                if (isset($this->names['catches'][strtolower($all[$i]->text)])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * What some names mean in this file. In a namespace, or beside an import of that name,
     * `catch (Throwable $e)` may catch nothing at all, and is_int() be a function of the site's.
     *
     * @param list<\PhpToken> $all
     * @return array{catches: array<string, true>, functions: array<string, true>, space: bool}
     *         `catches`: how PHP's own Throwable is written; `functions`: the imported ones
     */
    private static function meanings(array $all): array
    {
        [$spaces, $catches, $functions] = [0, [], []];
        $plain = null;

        foreach ($all as $at => $token) {
            $spaces += $token->is(T_NAMESPACE) ? 1 : 0;

            if (!$token->is(T_USE)) {
                continue;
            }

            for ($text = '', $i = $at + 1; isset($all[$i]) && !$all[$i]->is([';', '(']); $i++) {
                $text .= ' ' . strtolower($all[$i]->text);
            }

            // `use A\{B, function c as d}`: the part before the bracket belongs to each.
            [$first, $list] = str_contains($text, '{') ? explode('{', rtrim($text, ' }'), 2) : ['', $text];

            foreach (explode(',', $list) as $one) {
                $function = preg_match('/^\s*function\s/', $first . $one) === 1 || preg_match('/^\s*function\s/', $one) === 1;
                [$full, $as] = explode(' as ', trim((string) preg_replace('/^\s*(?:function|const)\s/', '', $one))) + ['', ''];
                $as = $as !== '' ? trim($as) : substr('\\' . $full, (int) strrpos('\\' . $full, '\\') + 1);

                if ($function) {
                    $functions[$as] = true;
                } elseif (trim($first) === '' && ltrim(trim($full), '\\') === 'throwable') {
                    $catches[$as] = true;
                } elseif ($as === 'throwable') {
                    $plain = false;
                }
            }
        }

        // An import belongs to its own namespace: with more than one, only the full name is sure.
        $catches = $spaces > 1 || $plain === false ? [] : $catches + ($spaces === 0 ? ['throwable' => true] : []);

        return ['catches' => $catches + ['\\throwable' => true], 'functions' => $functions, 'space' => $spaces > 0];
    }

    /**
     * Whether nothing past a try runs once it threw: every catch ends by leaving, or there is none.
     *
     * @param list<\PhpToken> $all
     * @param array<int, int>  $shuts see shuts()
     */
    private static function catchesLeave(array $all, int $at, array $shuts): bool
    {
        $end = $shuts[$at] ?? count($all);

        while (($all[$end + 1] ?? null)?->is(T_CATCH) === true) {
            $open = self::closing($all, $end + 2) + 1;
            $end = $shuts[$open] ?? count($all);

            // A break on the way goes on past the loop, not away.
            for ($i = $open; $i < $end; $i++) {
                if ($all[$i]->is([T_BREAK, T_CONTINUE, T_GOTO])) {
                    return false;
                }
            }

            for ($first = $end - 2, $depth = 0; $first > 0; $first--) {
                if ($depth === 0 && $all[$first]->is([';', '{', '}'])) {
                    break;
                }

                $depth += $all[$first]->is([')', ']', '}']) ? 1 : ($all[$first]->is(['(', '[', '{']) ? -1 : 0);
            }

            $last = array_slice($all, $first + 1, max(0, $end - $first - 2));

            if ($last === [] || ($all[$end - 1] ?? null)?->is(';') !== true || !self::leaves($last)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Where each bracket { shuts.
     *
     * @param list<\PhpToken> $all
     * @return array<int, int>
     */
    private static function shuts(array $all): array
    {
        $open = $shuts = [];

        foreach ($all as $at => $token) {
            if ($token->is(['{', T_DOLLAR_OPEN_CURLY_BRACES])) {
                $open[] = $at;
            } elseif ($token->is('}') && $open !== []) {
                $shuts[array_pop($open)] = $at;
            }
        }

        return $shuts;
    }

    /** Whether a colon after these tokens ends the `case 'a':` or `default:` of a switch. */
    private static function labels(array $tokens): bool
    {
        return isset($tokens[0]) && (($tokens[0]->is(T_DEFAULT) && count($tokens) === 1)
            || ($tokens[0]->is(T_CASE) && array_filter($tokens, static fn (\PhpToken $t): bool => $t->is('?')) === []));
    }

    /** Where the bracket of what an if or elseif asks opens; 0 for anything else. */
    private static function asks(array $tokens): int
    {
        return $tokens[0]->is([T_IF, T_ELSEIF]) ? 1 : ($tokens[0]->is(T_ELSE) && ($tokens[1] ?? null)?->is(T_IF) === true ? 2 : 0);
    }

    /** @param list<\PhpToken> $tokens */
    private function simple(array $tokens): void
    {
        $this->calls = [];
        $this->noteChecks($tokens);
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if ($token->is([T_ECHO, T_PRINT, T_OPEN_TAG_WITH_ECHO])) {
                $this->when($this->taken(array_slice($tokens, $i + 1)), 'page', $token, $tokens);
            } elseif ($token->is([T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE])) {
                $this->when($this->taken(array_slice($tokens, $i + 1)), 'include', $token, $tokens);
            } elseif ($token->is('`')) {
                $end = $i + 1;

                while ($end < $count && !$tokens[$end]->is('`')) {
                    $end++;
                }

                $this->when($this->taken(array_slice($tokens, $i + 1, $end - $i - 1)), 'command', $token, $tokens);
                $i = $end;

                continue;
            } elseif (($tokens[$i + 1] ?? null)?->is('(') === true) {
                $this->call($tokens, $i);
            }

            if ($this->inside && $token->is([T_RETURN, T_YIELD, T_YIELD_FROM])) {
                $this->does['gives'] += array_fill_keys(self::names($this->taken(array_slice($tokens, $i + 1))), true);
            }

            $this->verification($tokens, $i);
        }

        $this->assign($tokens);
        $this->noteNames($tokens);
    }

    /** @param list<\PhpToken> $tokens */
    private function call(array $tokens, int $at): void
    {
        $token = $tokens[$at];
        $args = self::arguments($tokens, $at + 1);
        $name = strtolower(ltrim($token->text, '\\'));
        $before = $tokens[$at - 1] ?? null;
        $method = $before?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON]) === true;
        $first = $args[0] ?? [];

        if ($token->is(T_VARIABLE)) {
            $this->when($method ? [] : [$this->dirty[$token->text][1] ?? ''], 'choose', $token, $tokens);

            return;
        }

        if ($token->is(T_EVAL)) {
            $this->when($this->taken($first), 'eval', $token, $tokens);
            $this->when(self::calls($first, self::DECODERS), 'hidden', $token, $tokens);

            return;
        }

        if ($token->is(T_EXIT)) {
            $this->when($this->taken($first), 'page', $token, $tokens);

            return;
        }

        if (!$token->is([T_STRING, T_NAME_FULLY_QUALIFIED]) || $before?->is([T_FUNCTION, T_NEW]) === true) {
            return;
        }

        $own = $this->ownCall($tokens, $at);

        if ($own !== '') {
            $this->putBy($own, $args, $token, $tokens);
        }

        if ($method) {
            if (in_array($name, self::SQL_METHODS, true)) {
                $this->when($this->taken($first), $this->sql($first) ? 'sql' : 'query', $token, $tokens);
            } elseif ($name === 'set_role' || $name === 'add_role') {
                $this->when(self::says($first, '/^administrator$/i'), 'admin', $token, $tokens);
            }

            return;
        }

        $second = $args[1] ?? [];
        $any = array_merge([], ...array_map(fn (array $one): array => $this->taken($one), $args));

        match (true) {
            in_array($name, self::COMMANDS, true) => $this->when($this->taken($first), 'command', $token, $tokens),
            in_array($name, ['assert', 'create_function'], true) => $this->when($any, 'eval', $token, $tokens),
            in_array($name, ['call_user_func', 'call_user_func_array'], true) => $this->when($this->taken($first), 'choose', $token, $tokens),
            in_array($name, ['mysqli_query', 'mysqli_multi_query', 'mysqli_prepare', 'pg_query'], true)
                => $this->when($this->taken($second ?: $first), $this->sql($second ?: $first) ? 'sql' : 'query', $token, $tokens),
            in_array($name, ['unserialize', 'maybe_unserialize'], true)
                => $this->when(!self::says($second, '/^allowed_classes$/') || self::says($second, '/^true$/i') ? $this->taken($first) : [], 'unserialize', $token, $tokens),
            $name === 'move_uploaded_file' => $this->when($this->taken($second, true), 'write', $token, $tokens),
            $name === 'file_put_contents' => $this->when($this->taken($first, true), 'write', $token, $tokens),
            in_array($name, ['copy', 'rename'], true) => $this->when($this->taken($second, true), 'write', $token, $tokens),
            $name === 'unlink' => $this->when($this->taken($first), 'write', $token, $tokens),
            in_array($name, ['file_get_contents', 'readfile', 'fopen', 'file', 'highlight_file', 'show_source'], true)
                => $this->when(self::says($first, '~^https?://[^/]+/~i') ? [] : $this->taken($first), 'read', $token, $tokens),
            in_array($name, ['printf', 'vprintf', 'print_r', 'var_dump'], true)
                => $this->when(self::says($second, '/^true$/i') || ($name === 'printf' && self::onlyNumbers($first)) ? [] : $any, 'page', $token, $tokens),
            $name === 'wp_redirect' => $this->when($this->leads($first), 'redirect', $token, $tokens),
            $name === 'header' => $this->when(
                isset($first[0], $first[1], $first[2])
                    && ((preg_match('/^[\'"]location:\s*[\'"]$/i', $first[0]->text) === 1 && $first[1]->is('.'))
                        || ($first[0]->is('"') && preg_match('/^location:\s*$/i', $first[1]->text) === 1))
                    ? $this->leads(array_slice($first, $first[2]->is(T_CURLY_OPEN) ? 3 : 2)) : [],
                'redirect',
                $token,
                $tokens
            ),
            $name === 'chmod' => $this->when(self::says($second, '/^0?o?777$/i'), 'chmod', $token, $tokens),
            in_array($name, ['wp_create_user', 'wp_insert_user', 'wp_update_user'], true)
                => $this->when(self::says($first, '/^administrator$/i'), 'admin', $token, $tokens),
            $name === 'grant_super_admin' => $this->when(true, 'admin', $token, $tokens),
            default => null,
        };
    }

    /**
     * `$x = $_GET['a']` leaves $x unhandled; `$x = (int) $_GET['a']` and `$x = 'b'` do not.
     *
     * @param list<\PhpToken> $tokens
     */
    private function assign(array $tokens): void
    {
        // foreach ($rows as $row): what $row holds is what $rows holds.
        if ($tokens[0]->is(T_FOREACH)) {
            $as = array_key_first(array_filter($tokens, static fn (\PhpToken $t): bool => $t->is(T_AS))) ?? count($tokens);
            $taken = $this->taken(array_slice($tokens, 2, max(0, $as - 2)));

            $this->shared(array_slice($tokens, $as), $taken);

            return;
        }

        if ($tokens[0]->is(T_UNSET)) {
            foreach (self::arguments($tokens, 1) as $one) {
                if (($one[0] ?? null)?->is(T_VARIABLE) === true) {
                    $this->clear($one[0]->text, self::withKeys($one, 0)[0]);
                }
            }

            return;
        }

        // [$a, $b] = explode(...): each of them may hold any of it.
        if ($tokens[0]->is(['[', T_LIST])) {
            $end = self::closing($tokens, $tokens[0]->is('[') ? 0 : 1);

            if (($tokens[$end + 1] ?? null)?->is('=') === true) {
                $this->shared(array_slice($tokens, 0, $end), $this->taken(array_slice($tokens, $end + 2)));

                return;
            }
        }

        foreach ($tokens as $i => $token) {
            if (!$token->is(T_VARIABLE)) {
                continue;
            }

            [$text, $end] = self::withKeys($tokens, $i);
            $sign = $tokens[$end + 1] ?? null;

            if ($sign === null || !$sign->is(['=', T_CONCAT_EQUAL, T_COALESCE_EQUAL])) {
                continue;
            }

            $value = array_slice($tokens, $end + 2);

            // basename() keeps an uploaded file's ending, which is the part that matters.
            $upload = array_filter($value, static fn (\PhpToken $t): bool => $t->text === '$_FILES') !== [];

            $taken = $this->taken($value, $upload);

            $query = $this->sql($value);

            if ($query) {
                $this->queries[self::whole($text)] = true;
            } elseif ($sign->is('=') && self::whole($text) === $text) {
                unset($this->queries[$text]);
            }

            if ($taken !== []) {
                // `.=` adds to what was there; `=` takes its place.
                [$sql, $from] = $sign->is('=') ? [false, ''] : ($this->held($tokens, $i) ?? [false, '']);
                $holds = [$sql || $query, self::together([$from, ...$taken])];

                if ($sign->is('=')) {
                    $this->forget($text);
                }

                $this->dirty[$text] = $holds;

                if ($text !== $token->text) {
                    $this->part($token->text, $text, $holds);
                }
            } elseif ($sign->is('=')) {
                $this->clear($token->text, $text);
            }

            return;
        }
    }

    /**
     * The variables a list or a loop fills: each of them may hold any of it.
     *
     * @param list<\PhpToken> $tokens
     * @param list<string>    $taken
     */
    private function shared(array $tokens, array $taken): void
    {
        for ($i = 0, $count = count($tokens); $i < $count; $i++) {
            if (!$tokens[$i]->is(T_VARIABLE)) {
                continue;
            }

            [$text, $end] = self::withKeys($tokens, $i);
            $variable = $tokens[$i]->text;
            $i = $end;

            if ($taken === []) {
                $this->clear($variable, $text);

                continue;
            }

            $this->forget($text);
            $this->dirty[$text] = [false, self::together($taken)];

            if ($text !== $variable) {
                $this->part($variable, $text, $this->dirty[$text]);
            }
        }
    }

    /** What a query's words are kept by: a variable or a property, without its keys. */
    private static function whole(string $text): string
    {
        return (string) strstr($text . '[', '[', true);
    }

    /** Whether a name is that of a part of $text: of `$a`, `$a['b']` and `$a->b`, not `$ab`. */
    private static function within(string $name, string $text): bool
    {
        return str_starts_with($name, $text . '[') || str_starts_with($name, $text . '->');
    }

    /** A part of a variable that holds what a visitor sent: also where the whole is used, or a part by a changing key. */
    private function part(string $variable, string $text, array $holds): void
    {
        $fixed = self::fixed($text);
        $this->parted[$variable] ??= [];

        if ($fixed) {
            $this->parted[$variable][$text] = true;
        } else {
            // It could be any part of what stands before the changing key, so none of those that was safe is so any more.
            // The whole name: one cut short at an accented letter would be another variable.
            preg_match('/^\$[\w\x80-\xff]+(?:\[(?:\'[^\']*\'|[\w\x80-\xff]+)\]|->[\w\x80-\xff]+)*/', $text, $first);
            // Were no name read, all of the variable counts.
            $whole = $first[0] ?? $variable;

            foreach (array_keys($this->parted[$variable]) as $part) {
                if (($this->dirty[$part][1] ?? null) === '' && ($whole === $variable || $part === $whole || self::within((string) $part, $whole))) {
                    unset($this->dirty[$part]);
                }
            }

            if ($whole !== $variable) {
                // `$a['b'][] = $x`: that is in $a['b'], and nowhere else in $a.
                $had = $this->dirty[$whole] ?? self::nearest($this->dirty, $whole) ?? [false, ''];
                $this->dirty[$whole] = [$had[0] || $holds[0], self::together([$had[1], $holds[1]])];
                $this->parted[$variable][$whole] = true;
                $fixed = true;
            }
        }

        if ($text[strlen($variable)] === '[') {
            // '[]' is all of them; '[*]' only those whose key is not known.
            foreach ($fixed ? ['[]'] : ['[]', '[*]'] as $all) {
                $had = $this->dirty[$variable . $all] ?? [false, ''];
                $this->dirty[$variable . $all] = [$had[0] || $holds[0], self::together([$had[1], $holds[1]])];
            }
        }
    }

    /** Whether a part is named by a fixed key, not by one that is worked out while it runs, or by none: `$a[]`. */
    private static function fixed(string $text): bool
    {
        return !str_contains(substr($text, 1), '$') && !str_contains($text, '[]') && !str_contains($text, '(');
    }

    /** A variable gets a value of its own: nothing it or its parts held is there any more. */
    private function forget(string $text): void
    {
        unset($this->dirty[$text]);

        if (($this->parted[substr($text, 0, strcspn($text, '[-'))] ?? []) !== [] || isset($this->parted[$text])) {
            foreach (array_keys($this->dirty) as $name) {
                if (self::within((string) $name, $text)) {
                    unset($this->dirty[$name]);
                }
            }
        }
    }

    /** A variable, or a part of one by a fixed key, is safe from here on; a changing key could be any part. */
    private function clear(string $variable, string $text): void
    {
        if ($text === $variable) {
            $this->forget($text);
        } elseif (self::fixed($text)) {
            foreach (array_keys($this->parted[$variable] ?? []) as $part) {
                if (self::within((string) $part, $text)) {
                    unset($this->dirty[$part]);
                }
            }

            $this->parted[$variable][$text] = true;
            $this->dirty[$text] = [false, ''];
        }
    }

    /**
     * A value that a check reads is handled from here on. Where an if asks, that is so only in the
     * branch where the check passed; in the other one the value is still what it was.
     *
     * @param list<\PhpToken> $tokens
     */
    private function noteChecks(array $tokens): void
    {
        $open = self::asks($tokens);
        $before = $tokens[0]->is([T_ELSE, T_ELSEIF, T_CATCH, T_FINALLY]) ? $this->failed['else'] : [];
        $this->failed = ['then' => $before, 'else' => $before];
        $looked = $this->looksAt($tokens, $open > 0);

        if ($looked === []) {
            return;
        }

        $asked = $open > 0 && self::closing($tokens, $open) === count($tokens) - 1;
        [$holds, $not] = $asked ? $this->proves(array_slice($tokens, $open + 1, -1)) : [$looked, $looked];

        foreach ($looked as $text => [$variable, $passed, $failed]) {
            foreach (['then' => $holds, 'else' => $not] as $branch => $proved) {
                unset($this->failed[$branch][$text]);

                if ($failed !== null && !self::covers($proved, $text)) {
                    $this->failed[$branch][$text] = [$variable, $failed, $passed];
                }
            }

            if (($this->chain[1] ?? null) !== null && !$this->chain[3] && !isset($this->checked[$text]) && self::fromRequest($text)) {
                // The branches before this one did not look at it.
                $this->chain[1][$text] ??= $failed;
            }

            $this->settle($variable, $text, $passed);
        }
    }

    /**
     * `$e = pathinfo($name, PATHINFO_EXTENSION)`: the name was read, and what that gave still has
     * to be looked at. See mark().
     *
     * @param list<\PhpToken> $tokens
     */
    private function noteNames(array $tokens): void
    {
        foreach ($tokens as $i => $token) {
            // `pathinfo($x);` on its own does nothing.
            if ($i === 0 || strtolower(ltrim($token->text, '\\')) !== 'pathinfo' || ($tokens[$i + 1] ?? null)?->is('(') !== true) {
                continue;
            }

            $read = self::arguments($tokens, $i + 1)[0];

            foreach ($read as $at => $one) {
                $text = $one->is(T_VARIABLE) ? self::withKeys($read, $at)[0] : '';
                [$sql, $names] = $text === '' ? [false, []] : $this->unhandled($read, $at, $text);

                if ($names !== []) {
                    $this->settle($one->text, $text, [$sql, self::together(array_map(static fn (string $name): string => self::mark($name, 'n', 'pathinfo'), $names))]);
                }
            }
        }
    }

    /**
     * What the variable at $at, written $text, holds that is unhandled: whether SQL, and its names.
     *
     * @param list<\PhpToken> $tokens
     * @return array{bool, list<string>}
     */
    private function unhandled(array $tokens, int $at, string $text): array
    {
        $holds = self::fromRequest($text) && !isset($this->checked[$text]) ? [false, $text] : $this->held($tokens, $at) ?? [false, ''];

        return [$holds[0], self::names([$holds[1]])];
    }

    /**
     * The values that checks in an expression look at, by name: the variable, what it holds once
     * the check has passed and what it holds where it has not, null for nothing.
     *
     * @param list<\PhpToken> $tokens
     * @return array<string, array{string, array{bool, string}|null, array{bool, string}|null}>
     */
    private function looksAt(array $tokens, bool $if): array
    {
        $out = [];

        foreach ($tokens as $i => $token) {
            $looked = [];
            $by = strtolower(ltrim($token->text, '\\'));

            if (
                ($tokens[$i + 1] ?? null)?->is('(') === true
                // `is_numeric($x);` on its own looks and does nothing about it.
                && ($token->is([T_SWITCH, T_MATCH]) || (($if || $i > 0) && in_array($by, self::CHECKS, true))
                    // An address that wp_validate_redirect() gives back is no check of the one it was given.
                    || ($token->is(T_STRING) && ($if || $token->text !== 'wp_validate_redirect') && preg_match(self::OWN_CHECK, $token->text) === 1))
            ) {
                $looked = array_slice($tokens, $i + 2, self::closing($tokens, $i + 1) - $i - 2);

                if ($by === 'filter_var' && self::unfiltered(self::arguments($tokens, $i + 1))) {
                    $looked = [];
                }
            } elseif ($token->is(self::EQUALS)) {
                // `$x === 'price'` looks at the value; `$x !== ''` only asks whether there is one.
                $right = $tokens[$i + 1] ?? null;

                if ($right?->is(T_CONSTANT_ENCAPSED_STRING) === true && strlen($right->text) > 2) {
                    $start = $i - 1;

                    while ($start > 0 && !$tokens[$start]->is(T_VARIABLE)) {
                        $start--;
                    }

                    $start = max(0, $start - ($start > 1 && strtolower(ltrim($tokens[$start - 2]->text, '\\')) === 'pathinfo' ? 2 : 0));
                    $looked = array_slice($tokens, $start, $i - $start);
                    $by = 'a comparison';
                }
            } elseif ($token->is(T_ISSET)) {
                // isset($allowed[$x]) looks $x up in a list.
                foreach (self::arguments($tokens, $i + 1) as $argument) {
                    $looked = array_merge($looked, isset($argument[0]) && !in_array($argument[0]->text, self::REQUEST, true) ? array_slice($argument, 1) : []);
                }
            }

            $within = -1;
            $ending = false;

            foreach ($looked as $at => $one) {
                if (strtolower(ltrim($one->text, '\\')) === 'pathinfo' && ($looked[$at + 1] ?? null)?->is('(') === true) {
                    $within = self::closing($looked, $at + 1);
                    $ending = self::ending($looked, $at, $within);
                }

                if (!$one->is(T_VARIABLE)) {
                    continue;
                }

                $text = self::withKeys($looked, $at)[0];
                [$sql, $names] = $this->unhandled($looked, $at, $text);
                $marked = static fn (string $safe, string $function): ?array => $names === [] ? null
                    : [$sql, self::together(array_map(static fn (string $name): string => self::mark($name, $safe, $function), $names))];

                if ($at > $within) {
                    $out[$text] = [$one->text, null, $marked('', $by)];
                    $out += $this->named($text, $names);
                } elseif (!isset($out[$text])) {
                    // in_array(pathinfo($name, PATHINFO_EXTENSION), $all) looks at the ending of the name only.
                    $out[$text] = [$one->text, $marked($ending ? 'x' : '', 'pathinfo'), $marked('', 'pathinfo')];
                }
            }
        }

        return $out;
    }

    /** Whether the pathinfo() at $at, whose bracket closes at $end, gives the ending of a name and nothing else. */
    private static function ending(array $tokens, int $at, int $end): bool
    {
        return self::says(self::arguments($tokens, $at + 1)[1] ?? [], '/^PATHINFO_EXTENSION$/')
            || (($tokens[$end + 1] ?? null)?->is('[') === true && self::says(array_slice($tokens, $end + 2, 1), '/^extension$/'));
    }

    /**
     * The names of files whose ending is what $text holds: `$name` for `$e`, after
     * `$e = pathinfo($name, PATHINFO_EXTENSION)`. As looksAt() gives them.
     *
     * @param list<string> $names what $text holds
     * @return array<string, array{string, array{bool, string}, array{bool, string}}>
     */
    private function named(string $text, array $names): array
    {
        $files = $out = [];

        foreach ($names as $name) {
            [$safe, , $source] = self::unmark($name);

            if (str_contains($safe, 'e') || (str_contains($safe, 'n') && str_ends_with($text, "['extension']"))) {
                $files[$source] = true;
            }
        }

        $sources = array_map(strval(...), array_keys($files));

        foreach ($files === [] ? [] : $this->dirty as $other => [$sql, $from]) {
            // Most hold nothing at all, or something else.
            if ($from === '' || $from[0] !== "\1" || str_replace($sources, '', $from) === $from) {
                continue;
            }

            $passed = self::together(array_map(static function (string $name) use ($files): string {
                [$safe, $function, $source] = self::unmark($name);

                return isset($files[$source]) && str_contains($safe, 'n') ? self::mark($name, 'x', $function) : $name;
            }, self::names([$from])));

            if ($passed !== $from && (string) $other !== $text) {
                $out[(string) $other] = [substr((string) $other, 0, strcspn((string) $other, '[-')), [$sql, $passed], [$sql, $from]];
            }
        }

        return $out;
    }

    /**
     * Which of the values that a condition looks at have passed a check when it holds, and which
     * when it does not, by name. One that is empty or not there is as good as checked. Where it
     * cannot be told which way round a check is asked, it counts for both.
     *
     * @param list<\PhpToken> $asked
     * @return array{array<string, array<mixed>>, array<string, array<mixed>>}
     */
    private function proves(array $asked, int $deep = 0): array
    {
        while (($asked[0] ?? null)?->is('(') === true && self::closing($asked, 0) === count($asked) - 1 && $deep < self::DEEPEST) {
            $asked = array_slice($asked, 1, -1);
            $deep++;
        }

        if ($asked === [] || $deep >= self::DEEPEST) {
            $looked = $this->looksAt($asked, true);

            return [$looked, $looked];
        }

        foreach ([T_LOGICAL_OR, T_LOGICAL_AND, T_BOOLEAN_OR, T_BOOLEAN_AND] as $sign) {
            $parts = self::cut($asked, [$sign]);

            if (count($parts) > 1) {
                $any = in_array($sign, [T_LOGICAL_OR, T_BOOLEAN_OR], true);
                [$holds, $fails] = $this->proves(array_shift($parts), $deep + 1);

                foreach ($parts as $part) {
                    [$one, $other] = $this->proves($part, $deep + 1);
                    $holds = $any ? self::both($holds, $one) : $holds + $one;
                    $fails = $any ? $fails + $other : self::both($fails, $other);
                }

                return [$holds, $fails];
            }
        }

        $sides = self::cut($asked, self::EQUALS);

        if (count($sides) === 2) {
            return $this->compares($sides, $asked[count($sides[0])]->is([T_IS_IDENTICAL, T_IS_EQUAL]), $asked, $deep);
        }

        if ($asked[0]->is('!')) {
            return array_reverse($this->proves(array_slice($asked, 1), $deep + 1));
        }

        $looked = $this->looksAt($asked, true);
        $there = $this->there($asked);

        if ($there !== []) {
            return [$looked, $there];
        }

        $open = (int) array_key_first(array_filter($asked, static fn (\PhpToken $t): bool => $t->is('(')));

        if (
            $open === 0 || self::closing($asked, $open) !== count($asked) - 1
            || ($open > 1 && !$asked[$open - 2]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON]))
        ) {
            return [$looked, $looked];
        }

        $arguments = self::arguments($asked, $open);

        if ($asked[0]->is([T_ISSET, T_EMPTY])) {
            // One of two that isset() asks about may well be there when it says no.
            $there = count($arguments) === 1 ? $this->there($arguments[0]) : [];

            return $asked[0]->is(T_ISSET) ? [$looked, $there] : [$there, []];
        }

        $name = strtolower(ltrim($asked[$open - 1]->text, '\\'));
        $finds = $name === 'preg_match' ? $arguments[0] : [];

        return match (true) {
            // validate_file() gives 0 for a good one.
            $name === 'validate_file' || self::fits($finds, self::FINDS_WRONG) => [[], $looked],
            in_array($name, self::CHECKS, true) || preg_match(self::OWN_CHECK, $asked[$open - 1]->text) === 1 => [$looked, []],
            default => [$looked, $looked],
        };
    }

    /**
     * proves() for `$x === 'a'`, `$x !== ''` and `preg_match(...) === 1`.
     *
     * @param list<list<\PhpToken>> $sides
     * @param list<\PhpToken>       $asked
     * @return array{array<string, array<mixed>>, array<string, array<mixed>>}
     */
    private function compares(array $sides, bool $same, array $asked, int $deep): array
    {
        $looked = $this->looksAt($asked, true);

        foreach ([$sides, array_reverse($sides)] as [$value, $fixed]) {
            $word = count($fixed) === 1 ? strtolower($fixed[0]->text) : '';

            if (in_array($word, ['true', 'false', '1', '0'], true) && self::calls($value, '/./')) {
                $yes = $same === in_array($word, ['true', '1'], true);
                $proves = $this->proves($value, $deep + 1);

                return $yes ? $proves : array_reverse($proves);
            }

            $proved = in_array($word, ["''", '""', 'null'], true) ? $this->there($value) : ($fixed !== [] && $fixed[0]->is(T_CONSTANT_ENCAPSED_STRING) && $word !== '' ? $looked : []);

            if ($proved !== []) {
                return $same ? [$proved, []] : [[], $proved];
            }
        }

        return [$looked, $looked];
    }

    /**
     * What is as good as checked when a variable is empty: itself, and a file's name whose ending it holds.
     *
     * @param list<\PhpToken> $value
     * @return array<string, array<mixed>> nothing when it is not a variable and no more
     */
    private function there(array $value): array
    {
        if (($value[0] ?? null)?->is(T_VARIABLE) !== true) {
            return [];
        }

        [$text, $end] = self::withKeys($value, 0);

        return $end === count($value) - 1 ? [$text => []] + $this->named($text, $this->unhandled($value, 0, $text)[1]) : [];
    }

    /**
     * An expression cut at some of its signs, not at those inside brackets.
     *
     * @param list<\PhpToken>  $tokens
     * @param list<int|string> $signs
     * @return list<list<\PhpToken>>
     */
    private static function cut(array $tokens, array $signs): array
    {
        $parts = [[]];
        $depth = 0;

        foreach ($tokens as $token) {
            $depth += $token->is(['(', '[']) ? 1 : ($token->is([')', ']']) ? -1 : 0);

            if ($depth === 0 && $token->is($signs)) {
                $parts[] = [];
            } else {
                $parts[count($parts) - 1][] = $token;
            }
        }

        return $parts;
    }

    /** What both of two lists of proved values say is so. */
    private static function both(array $one, array $other): array
    {
        return array_filter($one, static fn (string $text): bool => self::covers($other, $text), ARRAY_FILTER_USE_KEY)
            + array_filter($other, static fn (string $text): bool => self::covers($one, $text), ARRAY_FILTER_USE_KEY);
    }

    /** Whether a value, or the whole it is a part of, is among those that are proved. */
    private static function covers(array $proved, string $text): bool
    {
        return isset($proved[$text]) || ($proved !== [] && self::nearest($proved, $text) !== null);
    }

    /**
     * What was unhandled, with the values that a check did not pass as they were before it.
     *
     * @param array<string, array{bool, string}> $dirty
     * @param array<string, array{string, array{bool, string}, array{bool, string}|null}> $failed
     * @return array<string, array{bool, string}>
     */
    private function unpassed(array $dirty, array $failed): array
    {
        foreach ($failed as $text => [$variable, $holds]) {
            if (($dirty[$text] ?? null) !== $holds) {
                $dirty[$text] = $holds;
                $this->partOf($variable, $text);
            }
        }

        return $dirty;
    }

    /**
     * What is unhandled past a branch that leaves where a check did not pass: not the values it was about.
     *
     * @param array<string, array{bool, string}> $dirty
     * @param array<string, array{string, array{bool, string}, array{bool, string}|null}> $failed
     * @return array<string, array{bool, string}>
     */
    private function passed(array $dirty, array $failed): array
    {
        foreach ($failed as $text => [$variable, $holds, $passed]) {
            if (($dirty[$text] ?? null) === $holds) {
                $dirty = $this->looked($dirty, $variable, $text, $passed);
            }
        }

        return $dirty;
    }

    /** A value was looked at: from here on it holds $passed, null for nothing. */
    private function settle(string $variable, string $text, ?array $passed): void
    {
        $this->checked[$text] = true;

        if ($text === $variable && $passed === null) {
            $this->forget($text);
        }

        // Where only one part of it was looked at, that says nothing about the others.
        $this->dirty = $this->looked($this->dirty, $variable, $text, $passed);

        if ($this->chain !== null) {
            $this->chain[0] = $this->looked($this->chain[0], $variable, $text, $passed);
        }

        // Past a block that always runs it still counts, unless a break, continue or throw may
        // have left the block before this check; past an if it does not.
        for ($block = count($this->blocks) - 1; $block >= 0 && in_array($this->blocks[$block][4], ['', 'try', 'do'], true) && !isset($this->blocks[$block][7]); $block--) {
            $this->blocks[$block][1] = $this->looked($this->blocks[$block][1], $variable, $text, $passed);
            $this->blocks[$block][2][$text] = true;
        }
    }

    /**
     * What was unhandled before, once a check has looked at a variable or a part of one.
     *
     * @param array<string, array{bool, string}> $dirty
     * @param array{bool, string}|null           $passed what it holds from then on
     * @return array<string, array{bool, string}>
     */
    private function looked(array $dirty, string $variable, string $text, ?array $passed = null): array
    {
        if ($text === $variable && $passed === null) {
            unset($dirty[$variable]);
        } else {
            $this->partOf($variable, $text);
            $dirty[$text] = $passed ?? [false, ''];
        }

        return $dirty;
    }

    /** Remember that a variable has a part with a value of its own. */
    private function partOf(string $variable, string $text): void
    {
        $this->parted[$variable] ??= [];

        if (self::fixed($text)) {
            $this->parted[$variable][$text] = true;
        }
    }

    /**
     * What a visitor sent that an expression's value holds, unhandled, by name: `$_GET['q']`,
     * marked with the function it went through when the rules cannot tell what that did.
     *
     * @param list<\PhpToken> $tokens
     * @return list<string>
     */
    private function taken(array $tokens, bool $fileName = false): array
    {
        $found = [];

        if ($this->deep >= self::DEEPEST) {
            return array_map(static fn (string $one): string => self::undone($one, self::MANY), self::names([$this->sources($tokens)]));
        }

        $this->deep++;

        foreach (self::parts($tokens) as $part) {
            $count = count($part);

            for ($i = 0; $i < $count; $i++) {
                $token = $part[$i];
                $next = $part[$i + 1] ?? null;

                if ($token->is([T_INT_CAST, T_DOUBLE_CAST, T_BOOL_CAST])) {
                    $i = self::afterValue($part, $i + 1) - 1;
                } elseif ($token->is([T_ISSET, T_EMPTY]) || ($next?->is('(') === true && $token->is([T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED, T_VARIABLE, T_ARRAY, T_FN, T_FUNCTION]))) {
                    $end = self::closing($part, $i + 1);
                    array_push($found, ...$this->given($part, $i, $end, $fileName));
                    $i = $end;
                } elseif ($token->is('(') || $token->is('[')) {
                    $end = self::closing($part, $i);
                    array_push($found, ...$this->taken(array_slice($part, $i + 1, $end - $i - 1), $fileName));
                    $i = $end;
                } elseif ($token->is(T_VARIABLE)) {
                    [$text, $end] = self::withKeys($part, $i);

                    if (self::fromRequest($text) && !isset($this->checked[$text])) {
                        $found[] = $text;
                    } elseif (($part[$end + 1] ?? null)?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) !== true) {
                        // What an object's method gives is not the value itself.
                        $holds = $this->held($part, $i)[1] ?? '';

                        if ($holds !== '') {
                            $found[] = $holds;
                        }
                    }

                    $i = $end;
                }
            }
        }

        $this->deep--;

        return $found;
    }

    /**
     * What a call gives back of what a visitor sent.
     *
     * @param list<\PhpToken> $part
     * @return list<string>
     */
    private function given(array $part, int $at, int $end, bool $fileName): array
    {
        // Worked out once for each statement: calls in calls would be read again and again.
        return $this->calls[spl_object_id($part[$at]) . ($fileName ? 'f' : '')] ??= $this->answer($part, $at, $end, $fileName);
    }

    /**
     * @param list<\PhpToken> $part
     * @return list<string>
     */
    private function answer(array $part, int $at, int $end, bool $fileName): array
    {
        $token = $part[$at];
        $name = strtolower(ltrim($token->text, '\\'));
        $before = $part[$at - 1] ?? null;
        $method = $before?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON]) === true;
        $inside = array_slice($part, $at + 2, max(0, $end - $at - 2));

        // An object that was made with it, or that a call gave, is not the value itself.
        if (
            $token->is([T_ISSET, T_EMPTY, T_FN, T_FUNCTION]) || $before?->is(T_NEW) === true
            || ($part[$end + 1] ?? null)?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) === true
        ) {
            return [];
        }

        if ($token->is(T_ARRAY)) {
            return $this->taken($inside, $fileName);
        }

        $arguments = self::arguments($part, $at + 1);

        $own = $this->ownCall($part, $at);

        if ($own !== '') {
            return $this->backFrom($own, $arguments, $fileName);
        }

        if (!$method) {
            $read = self::readsRequest($name, $arguments);

            if ($read !== '') {
                return [$read];
            }

            if (self::passesOn($name) || ($fileName && $name === 'basename')) {
                if (in_array($name, ['sprintf', 'vsprintf'], true) && self::onlyNumbers($arguments[0] ?? [])) {
                    return [];
                }

                $taken = $this->taken($inside, $fileName);

                return in_array($name, self::UNDOES, true) || self::unescapes($name, $arguments) ? array_map(static fn (string $one): string => self::undone($one), self::names($taken)) : $taken;
            }

            if (
                (isset(self::DEFAULTS[$name]) || isset(self::ADDRESS[$name]) || in_array($name, ['array_map', 'array_filter', 'map_deep', 'pathinfo', 'preg_replace', 'filter_var'], true))
                && array_filter($arguments, static fn (array $one): bool => ($one[0] ?? null)?->is(T_STRING) === true && ($one[1] ?? null)?->is(':') === true) !== []
            ) {
                // f(default_value: $x, option: 'a'): which is which is not worked out.
                return $this->lost($inside, $name, $fileName);
            }

            if (isset(self::DEFAULTS[$name])) {
                return $this->taken($arguments[self::DEFAULTS[$name]] ?? [], $fileName);
            }

            if ($name === 'array_map' || $name === 'array_filter' || $name === 'map_deep') {
                // array_map('intval', $x) is intval($x), for each of them.
                [$each, $values] = $name === 'array_map' ? [$arguments[0] ?? [], $arguments[1] ?? []] : [$arguments[1] ?? [], $arguments[0] ?? []];
                $each = count($each) === 1 && $each[0]->is(T_CONSTANT_ENCAPSED_STRING) ? strtolower(trim($each[0]->text, '\'"\\')) : '';

                if ($name === 'array_filter') {
                    return in_array($each, self::CHECKS, true) ? [] : $this->taken($values, $fileName);
                }

                return $each === '' ? $this->through($name, false, $values, $fileName) : $this->through($each, false, $values, $fileName);
            }

            if ($name === 'pathinfo') {
                return $this->marked($arguments[0] ?? [], self::ending($part, $at, $end) ? 'e' : 'n', $name, $fileName);
            }

            // preg_replace('/[^a-z]/', '', $x) leaves only what it names, unless a limit ends it before all is read.
            if ($name === 'preg_replace' && in_array(implode('', array_map(static fn (\PhpToken $t): string => $t->text, $arguments[3] ?? [])), ['', '-1'], true) && self::fits($arguments[0] ?? [], self::LEAVES) && self::fits($arguments[1] ?? [], '~^[\'"][\w\-]*[\'"]$~')) {
                // A dot can make another file of it; a space or a line end another word of a command or a query.
                $safe = str_replace([str_contains($arguments[0][0]->text, '.') ? 'w' : '-', ...(preg_match('/ |\\\\s/', $arguments[0][0]->text) === 1 ? ['s', 'c'] : [])], '', 'pscirwu');

                return $safe === 'pscirwu' ? [] : $this->marked($arguments[2] ?? [], $safe, $name, $fileName);
            }

            // Without a filter, or with one that filters nothing, it is as it was sent.
            if ($name === 'filter_var' && self::unfiltered($arguments)) {
                return $this->taken($arguments[0] ?? [], $fileName);
            }

            if (isset(self::ADDRESS[$name])) {
                // What it adds cannot change the website an address leads to; the address can.
                $address = min(self::ADDRESS[$name], max(1, count($arguments) - 1));
                $address = $name === 'wp_nonce_url' ? 0 : $address;
                $added = array_merge([], ...array_values(array_diff_key($arguments, [$address => true])));

                return [...$this->marked($arguments[$address] ?? [], '', $name, $fileName), ...$this->marked($added, 'u', $name, $fileName)];
            }
        }

        if ($method && preg_match(self::DATABASE, $name) === 1 && preg_match(self::DATABASES, ($part[$at - 2] ?? null)?->text ?? '') !== 1) {
            // $page->replace('a', $x) is not a database's.
            return $this->lost($inside, $token->text, $fileName);
        }

        return $this->through($token->text, $method, $inside, $fileName);
    }

    /**
     * What is left of values after a function that is not the file's own: nothing, the values as
     * they were, or the values with a mark that says what they went through.
     *
     * @param list<\PhpToken> $values
     * @return list<string>
     */
    private function through(string $name, bool $method, array $values, bool $fileName): array
    {
        static $phps = null;
        $written = ltrim($name, '\\');
        $name = strtolower($written);
        $phps ??= array_flip(get_defined_functions()['internal']);

        if (!$method && self::passesOn($name)) {
            return $this->taken($values, $fileName);
        }

        $safe = '';

        foreach (self::SAFE_FOR as $names => $places) {
            if (preg_match($names, $name) === 1) {
                $safe = $places;

                break;
            }
        }

        $mayPass = !$method && in_array($name, self::MAY_PASS_ON, true);

        if (
            $safe === 'pscirwu' || ($safe === '' && self::looksUp($written, $method))
            || ($safe === '' && !$method && !$mayPass && (isset($phps[$name]) || in_array($name, self::CHECKS, true) || preg_match(self::EXTENSION, $name) === 1))
        ) {
            return [];
        }

        // One the rules do not know may undo an escape, so nothing counts from before it.
        $keeps = $safe !== '' || ($mayPass && !in_array($name, self::HANDS_ON, true)) || (!$method && preg_match(self::KEEPS_ESCAPES, $name) === 1);

        return $keeps ? $this->marked($values, $safe, $name, $fileName) : $this->lost($values, $name, $fileName);
    }

    /**
     * What a visitor sent that values hold, with the mark of a function they went through.
     *
     * @param list<\PhpToken> $values
     * @return list<string>
     */
    private function marked(array $values, string $safe, string $function, bool $fileName): array
    {
        return array_map(static fn (string $one): string => self::mark($one, $safe, $function), self::names($this->taken($values, $fileName)));
    }

    /**
     * What a visitor sent that values hold after a function that may have done anything with them:
     * safe for no place, whatever they went through before.
     *
     * @param list<\PhpToken> $values
     * @return list<string>
     */
    private function lost(array $values, string $function, bool $fileName): array
    {
        return array_map(static fn (string $one): string => self::undone($one, $function), self::names($this->taken($values, $fileName)));
    }

    /**
     * Whether a replacement takes an escape off: it looks for `&lt;`, `&#039;` or a backslash.
     *
     * @param list<list<\PhpToken>> $arguments
     */
    private static function unescapes(string $name, array $arguments): bool
    {
        $looksFor = ['str_replace' => 0, 'str_ireplace' => 0, 'strtr' => 1][$name] ?? null;

        foreach ($looksFor === null ? [] : $arguments[$looksFor] ?? [] as $token) {
            if ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE]) && preg_match('/&(?:lt|gt|quot|apos|#)|^[\'"]\\\\{2}[\'"]?/i', $token->text) === 1) {
                return true;
            }
        }

        return false;
    }

    /** Whether filter_var() is asked to filter nothing. */
    private static function unfiltered(array $arguments): bool
    {
        return !isset($arguments[1]) || self::says($arguments[1], '/^(?:FILTER_UNSAFE_RAW|FILTER_DEFAULT)$/');
    }

    /** Whether an argument is one fixed text, quotes and all, that fits a pattern. */
    private static function fits(array $argument, string $pattern): bool
    {
        return count($argument) === 1 && $argument[0]->is(T_CONSTANT_ENCAPSED_STRING) && preg_match($pattern, $argument[0]->text) === 1;
    }

    /** Whether a function gives back yes or no, how many, or what the website holds, and never what it was asked with; WordPress's selected() gives fixed words. */
    private static function looksUp(string $written, bool $method): bool
    {
        $name = strtolower($written);

        if ($method) {
            // isValid() asks, issueToken() does not.
            return preg_match(self::METHOD_ANSWERS, $written) === 1 || preg_match(self::DATABASE, $name) === 1;
        }

        return preg_match(self::ANSWERS, $name) === 1 || preg_match(self::FINDS, $name) === 1 || preg_match('/^(?:selected|checked|disabled|readonly)$/', $name) === 1;
    }

    /**
     * Which of the file's own functions a call calls, as FileFunctions names it; '' for none.
     * `f(...)` calls a function, `$this->f(...)`, `self::f(...)` and `static::f(...)` one of the
     * class, or the only one of that name in the file: from a class or a trait it builds on.
     *
     * @param list<\PhpToken> $tokens
     */
    private function ownCall(array $tokens, int $at): string
    {
        if ($this->own === null) {
            return '';
        }

        $name = strtolower(ltrim($tokens[$at]->text, '\\'));
        $before = $tokens[$at - 1] ?? null;

        if ($before?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON]) !== true) {
            return isset($this->own->written[$name]) && $tokens[$at]->is([T_STRING, T_NAME_FULLY_QUALIFIED]) && $before?->is([T_FUNCTION, T_NEW]) !== true ? $name : '';
        }

        $on = strtolower(ltrim(($tokens[$at - 2] ?? null)?->text ?? '', '\\'));

        if (!in_array($on, ['$this', 'self', 'static', 'parent'], true)) {
            return $before->is(T_DOUBLE_COLON) && isset($this->own->written[$on . '::' . $name]) ? $on . '::' . $name : '';
        }

        if ($on !== 'parent' && isset($this->own->written[$this->class . '::' . $name])) {
            return $this->class . '::' . $name;
        }

        $others = array_values(array_diff(array_unique($this->own->methods[$name] ?? []), [$this->class . '::' . $name]));

        return count($others) === 1 ? $others[0] : '';
    }

    /**
     * What one of the file's own functions does with what it is given: its parameters hold '@0',
     * '@1' and so on. Two of one name, each in its own if: what either does.
     *
     * @return array{gives: array<string, true>, puts: array<string, array{string, string}>}
     */
    private function learn(string $name): array
    {
        $does = FileFunctions::NOTHING;

        foreach ($this->own->written[$name] as $one) {
            $first = new self();
            [$first->own, $first->names, $first->learning, $first->inside, $first->class] = [$this->own, $this->names, true, true, $one['class']];

            foreach ($one['takes'] as $index => $parameter) {
                if (!$parameter['number']) {
                    $first->dirty[$parameter['name']] = [false, '@' . $index];
                }
            }

            $first->read($one['body']);
            $does['gives'] += $one['number'] ? [] : $first->does['gives'];
            $does['puts'] += $first->does['puts'];
        }

        return $does;
    }

    /**
     * What one of the file's own functions gives back for these arguments.
     *
     * @param list<list<\PhpToken>> $arguments
     * @return list<string>
     */
    private function backFrom(string $name, array $arguments, bool $fileName): array
    {
        $does = $this->own->does($name);
        $places = $this->own->places($name, $arguments);

        if ($does === null || $places === null) {
            return $does !== null && $does['gives'] === [] ? [] : $this->lost(self::unpacked($arguments), self::called($name), $fileName);
        }

        $out = $placed = [];

        foreach (array_keys($does['gives']) as $gives) {
            $source = self::unmark((string) $gives)[2];

            if ($source[0] !== '@') {
                $out[(string) $gives] = true;

                continue;
            }

            $placed[$source] ??= $this->placed($places[(int) substr($source, 1)] ?? [], $fileName);

            foreach ($placed[$source] as $one) {
                $out[self::after($one, (string) $gives)] = true;
            }
        }

        return array_map('strval', array_keys($out));
    }

    /**
     * Where one of the file's own functions puts what it is given: into the page, a query.
     *
     * @param list<list<\PhpToken>> $arguments
     * @param list<\PhpToken>       $tokens
     */
    private function putBy(string $name, array $arguments, \PhpToken $token, array $tokens): void
    {
        $does = $this->own->does($name);

        if ($does !== null && $does['puts'] === []) {
            return;
        }

        $places = $this->own->places($name, $arguments);

        if ($does === null || $places === null) {
            // Which of its parameters gets which value, or what it does with one, is not known.
            $taken = $this->lost(self::unpacked($arguments), self::called($name), false);

            foreach (array_unique(array_column($does['puts'] ?? [['', 'page']], 1)) as $rule) {
                $this->when($taken, $rule, $token, $tokens);
            }

            return;
        }

        $placed = [];

        foreach ($does['puts'] as [$what, $rule]) {
            $source = self::unmark($what)[2];
            $given = $places[(int) substr($source, 1)] ?? [];
            $placed[$source] ??= $this->placed($given, false);

            if ($rule === 'query' && array_filter($given, $this->sql(...)) !== []) {
                $rule = 'sql';
            }

            $this->when(array_map(static fn (string $one): string => self::after($one, $what), $placed[$source]), $rule, $token, $tokens);
        }
    }

    /** The name of one of the file's own functions as a person reads it. */
    private static function called(string $name): string
    {
        return (string) preg_replace('/^.*::/', '', $name);
    }

    /**
     * The values of arguments that are not given one by one, `...$all`.
     *
     * @param list<list<\PhpToken>> $arguments
     * @return list<\PhpToken>
     */
    private static function unpacked(array $arguments): array
    {
        $out = [];

        foreach ($arguments as $argument) {
            array_push($out, new \PhpToken(ord('('), '('), ...array_filter($argument, static fn (\PhpToken $t): bool => !$t->is(T_ELLIPSIS)));
            $out[] = new \PhpToken(ord(')'), ')');
        }

        return $out;
    }

    /**
     * What a visitor sent that a parameter is given.
     *
     * @param list<list<\PhpToken>> $given
     * @return list<string>
     */
    private function placed(array $given, bool $fileName): array
    {
        return self::names(array_merge([], ...array_map(fn (array $one): array => $this->taken($one, $fileName), $given)));
    }

    /**
     * Each name once.
     *
     * @param list<string> $taken
     * @return list<string>
     */
    private static function names(array $taken): array
    {
        return $taken === [] ? [] : array_values(array_diff(array_unique(explode("\0", implode("\0", $taken))), ['']));
    }

    /**
     * A name with what it went through: the places it is safe for now, and the first function the
     * rules cannot judge. Three more letters are about the name of a file: 'n' when pathinfo() has
     * read it, 'e' for the ending that gave, 'x' once that ending has passed a check.
     */
    private static function mark(string $name, string $safe, string $function): string
    {
        [$had, $first, $source] = self::unmark($name);

        return "\1" . count_chars($had . $safe, 3) . "\2" . ($first === '' ? $function : $first) . "\2" . $source;
    }

    /** What was given to one of the file's own functions, after all that the function did with it: $what is '@0' with its marks. */
    private static function after(string $given, string $what): string
    {
        [$safe, $function] = self::unmark($what);

        if (str_contains($safe, '!')) {
            [$given, $safe] = [self::undone($given, $function), str_replace('!', '', $safe)];
        }

        return $safe === '' && $function === '' ? $given : self::mark($given, $safe, $function);
    }

    /**
     * An escape taken off again: safe for no place any more. $by is a function that may have done
     * it, when the rules do not know. A parameter ('@0') may come with an escape: '!' says so.
     */
    private static function undone(string $name, string $by = ''): string
    {
        [$had, $function, $source] = self::unmark($name);
        $function = $by !== '' && ($had !== '' || $function === '') ? $by : $function;

        if ($source[0] === '@') {
            return "\1!\2" . $function . "\2" . $source;
        }

        return $had === '' && $function === '' ? $name : "\1\2" . $function . "\2" . $source;
    }

    /** @return array{string, string, string} the places it is safe for, the function, what a visitor sent */
    private static function unmark(string $name): array
    {
        return $name[0] === "\1" ? explode("\2", substr($name, 1), 3) : ['', '', $name];
    }

    /** A pattern for printf() that writes numbers and nothing else: '%d of %05.2f'. */
    private static function onlyNumbers(array $pattern): bool
    {
        return count($pattern) === 1 && $pattern[0]->is(T_CONSTANT_ENCAPSED_STRING)
            && preg_match('/%(?!%)[^a-zA-Z%]*[^dufFeEgGxXobc%\W\d]/', str_replace('%%', '', $pattern[0]->text)) !== 1;
    }

    /**
     * What a visitor sent that the variable at $at, or the part of it that is written there, holds.
     *
     * @param list<\PhpToken> $tokens
     * @return array{bool, string}|null
     */
    private function held(array $tokens, int $at): ?array
    {
        $variable = $tokens[$at]->text;

        if (!isset($this->parted[$variable])) {
            // An object's property is not the value itself.
            return ($tokens[$at + 1] ?? null)?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) === true ? null : $this->dirty[$variable] ?? null;
        }

        $parts = self::withKeys($tokens, $at)[2];

        foreach (array_reverse($parts) as $text) {
            if (isset($this->dirty[$text])) {
                return $text === $variable && ($tokens[$at + 1] ?? null)?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) === true ? null : $this->dirty[$text];
            }
        }

        // The whole of it, or a part that has parts of its own, or one that is chosen while it runs.
        while (count($parts) > 1 && !self::fixed($parts[count($parts) - 1])) {
            $changing = array_pop($parts);
        }

        $whole = count($parts) === 1;

        if ($whole && !isset($changing) && ($tokens[$at + 1] ?? null)?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) === true) {
            return null;
        }

        if ($whole && count($this->parted[$variable]) > 50) {
            return $this->dirty[$variable . '[]'] ?? null;
        }

        $all = $this->dirty[$variable . '[*]'] ?? [false, ''];
        $under = $parts[count($parts) - 1];

        foreach ($this->parted[$variable] as $part => $true) {
            if (isset($this->dirty[$part]) && $this->dirty[$part][1] !== '' && (str_starts_with($part, $under . '[') || (!$whole && str_starts_with($part, $under . '->')))) {
                $all = [$all[0] || $this->dirty[$part][0], self::together([$all[1], $this->dirty[$part][1]])];
            }
        }

        return $all[1] === '' ? null : $all;
    }

    /**
     * An expression cut at its commas, without the parts that only decide: the condition of a
     * ternary, and a comparison, whose value is yes or no.
     *
     * @param list<\PhpToken> $tokens
     * @return list<list<\PhpToken>>
     */
    private static function parts(array $tokens): array
    {
        $parts = [[]];
        $depth = 0;
        $decides = false;

        foreach ($tokens as $i => $token) {
            $depth += $token->is(['(', '[', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE]) ? 1 : ($token->is([')', ']', '}']) ? -1 : 0);

            if ($depth < 0) {
                break;
            }

            if ($depth === 0 && $token->is([',', T_DOUBLE_ARROW])) {
                if ($decides) {
                    array_pop($parts);
                }

                $parts[] = [];
                $decides = false;
            } elseif ($depth === 0 && $token->is('?') && ($tokens[$i + 1] ?? null)?->is(':') !== true) {
                array_pop($parts);
                $parts[] = [];
                $decides = false;
            } else {
                $decides = $decides || ($depth === 0 && $token->is([
                    T_IS_IDENTICAL, T_IS_EQUAL, T_IS_NOT_IDENTICAL, T_IS_NOT_EQUAL, T_IS_SMALLER_OR_EQUAL, T_IS_GREATER_OR_EQUAL,
                    T_BOOLEAN_AND, T_BOOLEAN_OR, T_INSTANCEOF, '<', '>',
                ]));
                $parts[count($parts) - 1][] = $token;
            }
        }

        if ($decides) {
            array_pop($parts);
        }

        return $parts;
    }

    /**
     * The arguments of a call whose bracket opens at $open.
     *
     * @param list<\PhpToken> $tokens
     * @return list<list<\PhpToken>>
     */
    private static function arguments(array $tokens, int $open): array
    {
        $end = self::closing($tokens, $open);
        $arguments = [[]];
        $depth = 0;

        for ($i = $open + 1; $i < $end; $i++) {
            $depth += $tokens[$i]->is(['(', '[']) ? 1 : ($tokens[$i]->is([')', ']']) ? -1 : 0);

            if ($depth === 0 && $tokens[$i]->is(',')) {
                $arguments[] = [];
            } else {
                $arguments[count($arguments) - 1][] = $tokens[$i];
            }
        }

        return $arguments;
    }

    /** @param list<\PhpToken> $tokens */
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

    /** Where the value that starts at $at ends: a variable with its keys, or a bracket. */
    private static function afterValue(array $tokens, int $at): int
    {
        if (($tokens[$at] ?? null)?->is('(') === true) {
            return self::closing($tokens, $at) + 1;
        }

        if (($tokens[$at] ?? null)?->is(T_VARIABLE) === true) {
            return self::withKeys($tokens, $at)[1] + 1;
        }

        return ($tokens[$at + 1] ?? null)?->is('(') === true ? self::closing($tokens, $at + 1) + 1 : $at + 1;
    }

    /**
     * A variable as it is written with its keys and properties, `$_GET['a']` or `$a->b['c']`,
     * where that ends, and each step on the way there.
     *
     * @param list<\PhpToken> $tokens
     * @return array{string, int, list<string>}
     */
    private static function withKeys(array $tokens, int $at): array
    {
        $text = $tokens[$at]->text;
        $parts = [$text];
        $end = $at;

        while (true) {
            $next = $tokens[$end + 1] ?? null;

            if ($next?->is('[') === true) {
                $close = self::closing($tokens, $end + 1);
            } elseif (
                $next?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) === true
                && ($tokens[$end + 2] ?? null)?->is(T_STRING) === true && ($tokens[$end + 3] ?? null)?->is('(') !== true
            ) {
                $close = $end + 2;
            } else {
                break;
            }

            $text .= str_replace(['"', '?->'], ["'", '->'], implode('', array_map(static fn (\PhpToken $t): string => $t->text, array_slice($tokens, $end + 1, $close - $end))));
            $parts[] = $text;
            $end = $close;
        }

        return [$text, $end, $parts];
    }

    private static function passesOn(string $name): bool
    {
        return in_array($name, self::PASSES_ON, true) || preg_match('/^(?:reset|next|prev)$/', $name) === 1;
    }

    /** filter_input() without a filter, and the body of the request, are as the visitor sent them: what is read, or ''. */
    private static function readsRequest(string $name, array $args): string
    {
        $reads = ($name === 'filter_input' && (!isset($args[2]) || self::says($args[2], '/^(?:FILTER_UNSAFE_RAW|FILTER_DEFAULT)$/')))
            || (in_array($name, ['file_get_contents', 'stream_get_contents'], true) && self::says($args[0] ?? [], '#^php://input$#i'));

        // Headers and the environment are what a visitor sends too: a web server puts headers in both.
        if (in_array($name, ['getallheaders', 'apache_request_headers', 'getenv', 'apache_getenv', 'filter_input_array'], true)) {
            return $name . '()';
        }

        return $reads ? str_replace('"', "'", implode('', array_map(static fn (\PhpToken $t): string => $t->text, array_merge(...$args)))) : '';
    }

    private static function fromRequest(string $text): bool
    {
        $name = strstr($text . '[', '[', true);

        if ($name === '$_FILES') {
            return preg_match("/'(?:name|full_path|type)'/", $text) === 1;
        }

        // The whole of $_SERVER, or a key that is only known when it runs, holds the headers too.
        return in_array($name, self::REQUEST, true)
            || ($name === '$_SERVER' && ($text === '$_SERVER' || str_starts_with($text, '$_SERVER[$')))
            || preg_match("/^\\\$GLOBALS\['?_(?:GET|POST|REQUEST|COOKIE|SERVER|ENV)\b/", $text) === 1
            || ($name === '$_SERVER' && preg_match("/\['?(?:" . implode('|', self::SERVER) . ")'?\]/", $text) === 1);
    }

    /**
     * What a visitor sent that an address starts with, which decides the website it leads to.
     *
     * @param list<\PhpToken> $tokens
     * @return list<string>
     */
    private function leads(array $tokens): array
    {
        while (isset($tokens[0], $tokens[1]) && $tokens[1]->is('(') && self::passesOn(strtolower($tokens[0]->text))) {
            $tokens = array_slice($tokens, 2);
        }

        if (!isset($tokens[0])) {
            return [];
        }

        if (($tokens[1] ?? null)?->is('(') === true && $tokens[0]->is([T_STRING, T_NAME_FULLY_QUALIFIED])) {
            // Where in the address a function puts it is not known, so this is never sure.
            $name = strtolower(ltrim($tokens[0]->text, '\\'));
            $given = array_filter(self::names($this->given($tokens, 0, self::closing($tokens, 1), false)), static fn (string $one): bool => !str_contains($one, '$_SERVER'));

            return array_map(static fn (string $one): string => self::mark($one, '', $name), array_values($given));
        }

        if (!$tokens[0]->is(T_VARIABLE)) {
            return [];
        }

        [$text, $end] = self::withKeys($tokens, 0);

        if (preg_match('/^\$_(?:GET|POST|REQUEST|COOKIE)\b/', $text) === 1) {
            return isset($this->checked[$text]) ? [] : [$text];
        }

        return ($tokens[$end + 1] ?? null)?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) === true ? [] : [$this->held($tokens, 0)[1] ?? ''];
    }

    /** @param list<\PhpToken> $tokens */
    private static function calls(array $tokens, string $pattern): bool
    {
        foreach ($tokens as $i => $token) {
            if (($tokens[$i + 1] ?? null)?->is('(') === true && preg_match($pattern, ltrim($token->text, '\\')) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @param list<\PhpToken> $tokens */
    private static function says(array $tokens, string $pattern): bool
    {
        foreach ($tokens as $token) {
            if ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_LNUMBER, T_STRING]) && preg_match($pattern, trim($token->text, '\'"')) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @param list<\PhpToken> $tokens */
    private function sql(array $tokens): bool
    {
        $words = '';

        foreach ($tokens as $at => $token) {
            if ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])) {
                $words .= trim($token->text, '\'"') . ' ';
            } elseif ($token->is(T_VARIABLE) && (isset($this->queries[$token->text]) || isset($this->queries[self::whole(self::withKeys($tokens, $at)[0])]) || ($this->held($tokens, $at)[0] ?? false))) {
                return true;
            }
        }

        return preg_match(self::SQL, $words) === 1;
    }

    /**
     * Certificate checks turned off: CURLOPT_SSL_VERIFYPEER, false or 'sslverify' => false.
     *
     * @param list<\PhpToken> $tokens
     */
    private function verification(array $tokens, int $at): void
    {
        $name = trim($tokens[$at]->text, '\'"');

        if (preg_match('/^(?:CURLOPT_SSL_VERIFYPEER|CURLOPT_SSL_VERIFYHOST|sslverify|verify_peer|verify_peer_name)$/', $name) !== 1) {
            return;
        }

        $sign = $tokens[$at + 1] ?? null;
        $value = strtolower(($tokens[$at + 2] ?? null)?->text ?? '');
        $this->when($sign?->is([',', T_DOUBLE_ARROW]) === true && in_array($value, ['false', '0'], true), 'tls', $tokens[$at], $tokens);
    }

    /**
     * A finding, when what a visitor sent reaches this place and nothing it went through makes it
     * safe there. It is sure unless each of them went through a function the rules cannot judge.
     *
     * @param bool|list<string> $taken what a visitor sent, or whether the code itself is the mistake
     * @param list<\PhpToken>   $statement
     */
    private function when(bool|array $taken, string $rule, \PhpToken $at, array $statement): void
    {
        if ($taken === false || $taken === []) {
            return;
        }

        $place = self::PLACE[$rule === 'query' ? 'sql' : $rule] ?? '-';
        $sure = $taken === true;
        $left = $through = [];
        $all = is_array($taken) ? implode("\0", $taken) : '';

        // Most often nothing has a mark, and then all of it counts.
        if (trim($all, "\0") !== '' && !str_contains($all, "\1") && !str_contains($all, '@')) {
            [$left, $sure, $taken] = [[$all], true, []];
        }

        foreach (is_array($taken) ? self::names($taken) : [] as $name) {
            [$safe, $function, $source] = self::unmark($name);

            // PHP takes the folders off the name of an uploaded file, not off its full_path, as basename() does: past a check of its ending, 'x', it may name a file.
            if (str_contains($safe, $place) || ($place === 'w' && str_contains($safe, 'x') && (str_contains($safe, 'i') || preg_match("/^\\\$_FILES\[[^\]]*\]\['name'\]/", $source) === 1))) {
                continue;
            }

            if ($source[0] === '@') {
                if ($this->inside) {
                    $this->does['puts'][$rule . $name] = [$name, $rule];
                }

                continue;
            }

            $left[] = $name;
            $sure = $sure || $function === '';
            $through[] = $function;
        }

        // 'query' is a method that may be a database's, given words the rules did not see.
        if ($this->learning || $rule === 'query' || ($left === [] && !$sure)) {
            return;
        }

        $from = self::together([$this->sources($statement), ...$left]);

        // What was made safe on the way is not one more value.
        if (str_contains($from, "\1")) {
            $from = self::together(array_filter(explode("\0", $from), static function (string $name) use ($sure, $place): bool {
                [$safe, $function] = self::unmark($name);

                return $sure ? $function === '' : !str_contains($safe, $place);
            }));
        }

        $this->found[] = [
            'rule' => $rule,
            'line' => $at->line,
            'message' => $sure ? self::MESSAGES[$rule] : 'What a visitor sends goes through ' . $through[0] . (str_contains($through[0], ' ') ? '' : '()') . ' first, and these checks cannot tell if that makes it safe here. If it does not: '
                . lcfirst(self::MESSAGES[$rule]),
            'code' => implode(' ', array_map(static fn (\PhpToken $t): string => $t->text, $statement)),
            'from' => $from,
            'sure' => $sure,
        ];
    }

    /**
     * Everything a visitor sends that a statement names, or a variable in it holds. See together().
     *
     * @param list<\PhpToken> $tokens
     */
    private function sources(array $tokens): string
    {
        $found = [];

        foreach ($tokens as $i => $token) {
            if ($token->is(T_VARIABLE)) {
                $text = self::withKeys($tokens, $i)[0];
                $found[] = self::fromRequest($text) ? $text : ($this->held($tokens, $i)[1] ?? '');
            } elseif (($tokens[$i + 1] ?? null)?->is('(') === true) {
                $found[] = self::readsRequest(strtolower(ltrim($token->text, '\\')), self::arguments($tokens, $i + 1));
            }
        }

        return self::together($found);
    }

    /**
     * Names of what a visitor sends as one text: each once, in order, a zero byte between them.
     * More of them than any real file has become their hash, so a file cannot fill the memory.
     *
     * @param list<string> $names
     */
    private static function together(array $names): string
    {
        $names = self::names($names);
        sort($names, SORT_STRING);
        $text = implode("\0", $names);

        if (strlen($text) <= 10000) {
            return $text;
        }

        // Marked names come first, so when the last has a mark they all do.
        return ($names[count($names) - 1][0] === "\1" ? "\1\2" . self::MANY . "\2" : '') . hash('sha256', $text);
    }

    /**
     * What is unhandled after one of these branches ran, whichever it was.
     *
     * @param array<string, array{bool, string}> ...$branches
     * @return array<string, array{bool, string}>
     */
    private function either(array ...$branches): array
    {
        $all = [];

        foreach ($branches as $at => $branch) {
            // A part that only one of the branches names is, in the other, what the whole is there.
            if ($at > 0 && $this->parted !== []) {
                $branch = self::spelled($branch, $all);
                $all = self::spelled($all, $branch);
            }

            // What a visitor sent and a branch does not name is, there, as it came.
            foreach ($at > 0 ? array_diff_key($branch, $all) + array_diff_key($all, $branch) : [] as $name => $value) {
                if (self::fromRequest((string) $name)) {
                    $all[$name] = [$value[0], self::together([$value[1], (string) $name])];
                    unset($branch[$name]);
                }
            }

            $both = array_intersect_key($branch, $all);
            $all += $branch;

            foreach ($both as $name => $value) {
                if ($value !== $all[$name]) {
                    $all[$name] = [$value[0] || $all[$name][0], self::together([$value[1], $all[$name][1]])];
                }
            }
        }

        return $all;
    }

    /**
     * A branch with the parts of its variables that another one names and it does not.
     *
     * @param array<string, array{bool, string}> $branch
     * @param array<string, array{bool, string}> $other
     * @return array<string, array{bool, string}>
     */
    private static function spelled(array $branch, array $other): array
    {
        foreach (array_diff_key($other, $branch) as $name => $value) {
            $whole = preg_match('/\[\*?\]$/', (string) $name) === 1 ? null : self::nearest($branch, (string) $name);

            if ($whole !== null) {
                $branch[$name] = $whole;
            }
        }

        return $branch;
    }

    /**
     * What a part holds that has no value of its own: `$a['b']['c']` is what `$a['b']` is, or else what `$a` is.
     *
     * @param array<string, array{bool, string}> $dirty
     * @return array{bool, string}|null
     */
    private static function nearest(array $dirty, string $name): ?array
    {
        while (($cut = str_ends_with($name, ']') ? strrpos($name, '[') : strrpos($name, '->')) > 0) {
            $name = substr($name, 0, $cut);

            if (isset($dirty[$name])) {
                return $dirty[$name];
            }
        }

        return null;
    }

    private const MESSAGES = [
        'eval' => 'It runs what a visitor sends as PHP code. Use fixed code, and only compare what is sent with it.',
        'hidden' => 'It runs code that is hidden in encoded text. Write the code out plainly.',
        'built' => 'It runs PHP code or a server command made from something other than fixed text. Write out what it runs, or do this another way.',
        'choose' => 'A visitor can choose which function runs. Choose it from a fixed list instead.',
        'command' => 'It puts what a visitor sends into a server command. Leave it out, or pass it through escapeshellarg().',
        'include' => 'A visitor can choose which file is loaded as code. Choose it from a fixed list instead.',
        'sql' => 'It puts what a visitor sends straight into a database query. Use a prepared query with placeholders.',
        'page' => 'It shows what a visitor sends without making it safe first, so a link could run a script on the page. Escape it, for example with htmlspecialchars() or esc_html().',
        'unserialize' => 'It unserialises what a visitor sends, which can run code. Use json_decode() instead.',
        'write' => 'A visitor can choose the name of the file that is written or deleted. Check the ending against a fixed list and give the file a name of your own.',
        'read' => 'A visitor can choose which file or address is read. Choose it from a fixed list instead.',
        'redirect' => 'A link could send visitors on to any other website. Use wp_safe_redirect(), or check the address first.',
        'tls' => 'It turns off the certificate check, so the connection can be read and changed on the way. Leave the check on.',
        'chmod' => 'It lets every account on the server change the file (0777). Use 0644 for a file and 0755 for a folder.',
        'admin' => 'It gives administrator rights from the site\'s own code. Add administrators on the site\'s own Users page.',
        'script' => 'It puts part of the page\'s address into the page as HTML, so a link could run a script. Use textContent instead.',
        'raw' => 'It shows what a visitor sends without making it safe first. Leave out the raw filter.',
    ];

    // ------------------------------------------------------- scripts and twig --

    /** @return list<array{rule: string, line: int, message: string, code: string, from: string, sure: bool}> */
    private static function js(string $code): array
    {
        $source = '(?:location\.(?:search|hash|href)|document\.(?:URL|documentURI|referrer)|window\.name\b|URLSearchParams\s*\()';
        $handled = '/\b(?:encodeURIComponent|encodeURI|parseInt|parseFloat|Number|escapeHtml|escapeHTML|escape_html|escape|sanitize\w*|createTextNode)\s*\(|DOMPurify/';
        $names = [];

        for ($round = 0; $round < 3; $round++) {
            $from = $names === [] ? $source : '(?:' . $source . '|\b(?:' . implode('|', array_map('preg_quote', array_keys($names))) . ')\b)';
            preg_match_all('/\b(?:var|let|const)\s+([A-Za-z_$][\w$]*)\s*=\s*([^;\n]{1,400})/', $code, $sets, PREG_SET_ORDER);

            foreach ($sets as [, $name, $value]) {
                if (preg_match('/' . $from . '/', $value) === 1 && preg_match($handled, $value) !== 1 && preg_match('/[!=]==?|\?/', $value) !== 1) {
                    $names[$name] = trim($value);
                }
            }
        }

        $from = $names === [] ? $source : '(?:' . $source . '|(?<![\w$.\'"-])(?:' . implode('|', array_map('preg_quote', array_keys($names))) . ')(?![\w$\'":-]))';
        $sinks = '/(?:\.(?:innerHTML|outerHTML)\s*\+?=(?!=)|\bdocument\.write(?:ln)?\s*\(|\.insertAdjacentHTML\s*\(|(?<![\w$.])eval\s*\(|\bnew\s+Function\s*\(|\.html\s*\()([^;\n]{1,600})/';
        $found = [];
        preg_match_all($sinks, $code, $uses, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        foreach ($uses as $use) {
            // A minified file is somebody's library, written on one long line. check() says it was not read.
            $start = strrpos(substr($code, 0, $use[0][1]), "\n");

            if (strcspn($code, "\n", $start === false ? 0 : $start + 1) > self::LONG) {
                continue;
            }

            $lead = ltrim(substr($code, $start === false ? 0 : $start + 1, $use[0][1] - ($start === false ? 0 : $start + 1)));

            if (
                str_starts_with($lead, '//') || str_starts_with($lead, '*')
                || preg_match('/' . $from . '/', $use[1][0]) !== 1 || preg_match($handled, $use[1][0]) === 1
            ) {
                continue;
            }

            $found[] = [
                'rule' => 'script',
                'line' => substr_count($code, "\n", 0, $use[0][1]) + 1,
                'message' => self::MESSAGES['script'],
                'code' => (string) preg_replace('/\s+/', ' ', trim($use[0][0])),
                'from' => implode("\0", array_filter($names, static fn (string $name): bool => preg_match('/(?<![\w$])' . preg_quote($name, '/') . '(?![\w$])/', $use[1][0]) === 1, ARRAY_FILTER_USE_KEY)),
                'sure' => true,
            ];
        }

        return $found;
    }

    /** @return list<array{rule: string, line: int, message: string, code: string, from: string, sure: bool}> */
    private static function twig(string $code): array
    {
        $found = [];
        preg_match_all('/\{\{[^}]*\bapp\.request\.[^}]*\|\s*raw\b[^}]*\}\}/', $code, $uses, PREG_OFFSET_CAPTURE);

        foreach ($uses[0] as [$text, $offset]) {
            $found[] = [
                'rule' => 'raw',
                'line' => substr_count($code, "\n", 0, $offset) + 1,
                'message' => self::MESSAGES['raw'],
                'code' => (string) preg_replace('/\s+/', ' ', $text),
                'from' => '',
                'sure' => true,
            ];
        }

        return $found;
    }
}
