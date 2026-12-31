<?php

declare(strict_types=1);

namespace Webgentic\Local\Attach;

use ZipArchive;

/**
 * Decides what an attached file is, and whether it may be kept.
 *
 * Everything here works from the file's bytes. The type the browser declared and the name the
 * person gave it are hints at most: a name never reaches the disk, and a declared type can
 * choose among kinds of text but never turns other bytes into a picture, a PDF or a Word file.
 *
 * What is kept: pictures (PNG, JPEG, GIF, WebP), PDF, Word (.docx), plain text of the kinds in
 * TEXT_TYPES, and the files inside a zip. Everything else is refused with a sentence written
 * for the person, so a stored file is always one of four kinds and has an extension this class
 * chose. The agent only ever reads these files, and it reads them through the guard, so a stored
 * file cannot run.
 *
 * Kept files are written into a directory the caller names, under generated names. A Word file
 * also gets a plain-text copy, because the agent has no shell and could not open it otherwise.
 *
 * The sniffing is done here rather than by the `fileinfo` extension, so the verdict is the same
 * on every server and in tests. `fileinfo` is used as well, when it is present, only to refuse
 * more: scripts and executables that the short list of magic numbers below does not know.
 *
 * @phpstan-type Accepted array{
 *     display_name: string,
 *     ext: string,
 *     kind: string,
 *     path: string,
 *     bytes: int,
 *     sha256: string,
 *     text_path: ?string
 * }
 * @phpstan-type Refusal array{display_name: string, reason: string}
 */
final class FilePolicy
{
    public const KIND_IMAGE = 'image';
    public const KIND_PDF = 'pdf';
    public const KIND_DOCX = 'docx';
    public const KIND_TEXT = 'text';

    /** The largest file: 99 MB. */
    public const MAX_FILE_BYTES = 103809024;
    /** The largest file inside a zip: 20 MB. */
    public const MAX_MEMBER_BYTES = 20971520;
    /** How many entries of a zip are looked at. */
    public const MAX_ENTRIES_SCANNED = 500;
    /** How many files are kept from one zip. Refused entries do not use up a place. */
    public const MAX_MEMBERS_STORED = 25;
    /** How much of a zip is unpacked and examined in all, kept or not. */
    private const MAX_EXAMINED_BYTES = 207618048;
    /** The most `word/document.xml` that is read to make the text copy of a Word file. */
    private const MAX_DOCX_XML_BYTES = 20971520;
    private const SNIFF_BYTES = 8192;

    private const NOT_ALLOWED = 'that file type is not allowed';
    private const NOT_SUPPORTED = 'that file type is not supported yet';
    private const NO_ZIP_SUPPORT = 'zip attachments are not supported on this server';
    private const MEMBER_TOO_LARGE = 'that file is too large (the limit inside a zip is 20 MB)';
    private const ZIP_HAS_NOTHING = 'the zip contained no supported files (pictures, PDF, Word or text). '
        . 'Send the files one by one.';

    /**
     * The extension kept for each kind of text, by declared type. The table is closed: nothing
     * outside it is ever used as a stored extension for text.
     *
     * @var array<string, string>
     */
    private const TEXT_TYPES = [
        'text/plain' => 'txt',
        'text/csv' => 'csv',
        'text/markdown' => 'md',
        'text/html' => 'html',
        'text/css' => 'css',
        'text/xml' => 'xml',
        'application/xml' => 'xml',
        'application/json' => 'json',
        'application/javascript' => 'js',
        'text/javascript' => 'js',
        'message/rfc822' => 'eml',
    ];

    /**
     * The same table by the extension of the person's file name, for when the declared type is
     * not in TEXT_TYPES. The name chooses among these and nothing else.
     *
     * @var array<string, string>
     */
    private const TEXT_NAMES = [
        'txt' => 'txt',
        'csv' => 'csv',
        'md' => 'md',
        'markdown' => 'md',
        'html' => 'html',
        'htm' => 'html',
        'css' => 'css',
        'xml' => 'xml',
        'json' => 'json',
        'js' => 'js',
        'mjs' => 'js',
        'eml' => 'eml',
    ];

    /**
     * Start-of-file markers of programs and libraries. A script is refused by what it starts with
     * (see startsLikeScript()).
     *
     * @var list<string>
     */
    private const PROGRAM_MAGIC = [
        "\x7FELF",
        "\xCA\xFE\xBA\xBE",
        "\xFE\xED\xFA\xCE",
        "\xFE\xED\xFA\xCF",
        "\xCE\xFA\xED\xFE",
        "\xCF\xFA\xED\xFE",
    ];

    /**
     * What `fileinfo` may say about a file that is refused as a program or script.
     *
     * @var list<string>
     */
    private const PROGRAM_MIME = [
        'text/x-php',
        'text/x-shellscript',
        'text/x-perl',
        'application/x-executable',
        'application/x-sharedlib',
        'application/x-mach-binary',
        'application/x-dosexec',
    ];

    /** Major brands of HEIC, HEIF and AVIF files, which phones produce. */
    private const HEIF_BRANDS = [
        'heic', 'heix', 'hevc', 'hevx', 'heim', 'heis', 'hevm', 'hevs', 'mif1', 'msf1', 'avif', 'avis',
    ];

    /**
     * Judge one uploaded file and keep what may be kept.
     *
     * @param string $source       The file as it arrived. It is left alone unless $consume is set.
     * @param string $declaredType The type the browser reported. A hint only.
     * @param string $name         The name the person's computer gave it. Cleaned; never a path.
     * @param string $outDir       Where kept files are written. It must exist.
     * @param string $prefix       Start of every kept file's generated name inside $outDir.
     * @param bool   $consume      Move $source into $outDir instead of copying it, when it is kept
     *                             whole (not a zip). A zip, and a file that is refused, stay put.
     * @return array{accepted: list<Accepted>, refused: list<Refusal>} `refused` is empty when
     *         everything was kept, and holds one entry per file left out. A zip that gives
     *         nothing has a first entry naming the zip itself.
     */
    public function judge(
        string $source,
        string $declaredType,
        string $name,
        string $outDir,
        string $prefix,
        bool $consume = false
    ): array {
        $display = self::cleanName($name);
        $declared = self::cleanType($declaredType);
        $accepted = [];
        $refused = [];
        $counter = 0;

        $verdict = $this->classify($source, $declared, self::nameExtension($display), false);

        if (isset($verdict['reason'])) {
            return ['accepted' => [], 'refused' => [self::refusal($display, $verdict['reason'])]];
        }

        if ($verdict['kind'] === 'zip') {
            $this->expand($source, $display, $outDir, $prefix, $counter, $accepted, $refused);

            return ['accepted' => $accepted, 'refused' => $refused];
        }

        $stored = $this->store($source, $verdict, $display, $outDir, $prefix, $counter, $consume);

        if (isset($stored['reason'])) {
            return ['accepted' => [], 'refused' => [self::refusal($display, $stored['reason'])]];
        }

        return ['accepted' => [$stored], 'refused' => []];
    }

    /**
     * A name that is safe to show and to put between quotes in a prompt.
     *
     * Only the last part of a path is kept. Control characters and leading dots go, anything
     * outside letters, digits, space, dot, hyphen and underscore becomes an underscore, and the
     * result is at most 80 characters. A name that comes out empty is "file".
     */
    public static function cleanName(string $name): string
    {
        $name = str_replace('\\', '/', $name);
        $slash = strrpos($name, '/');
        $name = $slash === false ? $name : substr($name, $slash + 1);
        $name = (string) preg_replace('/[\x00-\x1F\x7F]/', '', $name);
        $name = ltrim(trim($name), '.');

        // One underscore per character where the name is valid UTF-8, so "café" is not "caf__".
        $replaced = preg_replace('/[^A-Za-z0-9 ._-]/u', '_', $name);
        $name = is_string($replaced) ? $replaced : (string) preg_replace('/[^A-Za-z0-9 ._-]/', '_', $name);
        $name = trim(substr($name, 0, 80));

        return $name === '' ? 'file' : $name;
    }

    /** The declared type if it looks like one, otherwise `application/octet-stream`. */
    public static function cleanType(string $type): string
    {
        $type = strtolower(trim($type));

        return preg_match('/^[a-z0-9.+\/-]{1,100}$/D', $type) === 1 ? $type : 'application/octet-stream';
    }

    /**
     * The media type of a picture from its first bytes, or null when they are not one of the
     * four kept picture formats. Used to check a stored picture again before it is shown.
     */
    public static function imageType(string $head): ?string
    {
        return match (self::pictureExtension($head)) {
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            default => null,
        };
    }

    // ------------------------------------------------------------------ classifying --

    /**
     * Work out what a file is without keeping it.
     *
     * @return array{reason: string}|array{kind: string, ext: string}
     *         A refusal, or the kind and stored extension. The kind `zip` is a plain zip that
     *         is to be expanded.
     */
    private function classify(string $path, string $declared, string $nameExt, bool $isMember): array
    {
        clearstatcache(true, $path);
        $size = @filesize($path);

        if ($size === false || $size === 0) {
            return ['reason' => 'that file is empty'];
        }

        $head = self::head($path);

        if (self::isProgram($head) || self::startsLikeScript($head) || self::finfoRefuses($head)) {
            return ['reason' => self::NOT_ALLOWED];
        }

        if (self::looksLikeSvg($head) || $declared === 'image/svg+xml') {
            return ['reason' => self::NOT_SUPPORTED];
        }

        $picture = self::pictureExtension($head);

        if ($picture !== null) {
            return ['kind' => self::KIND_IMAGE, 'ext' => $picture];
        }

        if (str_starts_with($head, '%PDF-')) {
            return ['kind' => self::KIND_PDF, 'ext' => 'pdf'];
        }

        if (str_starts_with($head, "PK\x05\x06")) {
            return ['reason' => self::ZIP_HAS_NOTHING];
        }

        if (str_starts_with($head, "PK\x03\x04")) {
            return $this->classifyZip($path, $isMember);
        }

        if (str_starts_with($head, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) {
            return ['reason' => self::NOT_SUPPORTED . '. Save it as .docx or PDF.'];
        }

        if (self::isHeif($head)) {
            return ['reason' => self::NOT_SUPPORTED . '. Save it as JPEG first.'];
        }

        // Everything else that is not text is refused here: BMP, TIFF, audio, video and every
        // archive format. None of them is valid UTF-8 without a zero byte, so no list of their
        // magic numbers is needed.
        if (!self::isUtf8Text($path)) {
            return ['reason' => self::NOT_SUPPORTED];
        }

        return ['kind' => self::KIND_TEXT, 'ext' => self::textExtension($declared, $nameExt)];
    }

    /**
     * A zip is a Word file, an office file that is not supported, or a plain zip.
     *
     * The declared type plays no part: a Word file is a zip with the parts Word writes, and
     * nothing else is treated as one.
     *
     * @return array{reason: string}|array{kind: string, ext: string}
     */
    private function classifyZip(string $path, bool $isMember): array
    {
        if (!class_exists(ZipArchive::class)) {
            return ['reason' => self::NO_ZIP_SUPPORT];
        }

        $zip = new ZipArchive();

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return ['reason' => 'that does not look like a valid zip file'];
        }

        try {
            if ($zip->locateName('[Content_Types].xml') !== false && $zip->locateName('word/document.xml') !== false) {
                return ['kind' => self::KIND_DOCX, 'ext' => 'docx'];
            }

            $mimetype = $zip->locateName('mimetype') !== false ? (string) $zip->getFromName('mimetype', 200) : '';

            if (
                $zip->locateName('xl/workbook.xml') !== false
                || $zip->locateName('ppt/presentation.xml') !== false
                || str_starts_with($mimetype, 'application/vnd.oasis.opendocument')
            ) {
                return ['reason' => self::NOT_SUPPORTED . '. Save it as PDF or CSV.'];
            }
        } finally {
            $zip->close();
        }

        // A zip inside a zip is never opened, so a small file cannot unpack into a large one.
        return $isMember ? ['reason' => self::NOT_SUPPORTED] : ['kind' => 'zip', 'ext' => 'zip'];
    }

    /** The first bytes of a file, for sniffing. */
    private static function head(string $path): string
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return '';
        }

        $head = (string) fread($handle, self::SNIFF_BYTES);
        fclose($handle);

        return $head;
    }

    private static function isProgram(string $head): bool
    {
        foreach (self::PROGRAM_MAGIC as $magic) {
            if (str_starts_with($head, $magic)) {
                return true;
            }
        }

        // "MZ" is also how a text file about a company called MZ can begin. A real program has
        // zero bytes in the header that follows, and a text file has none.
        return str_starts_with($head, 'MZ') && str_contains($head, "\0");
    }

    /** A shebang line, or a PHP open tag, as the first thing in the file. */
    private static function startsLikeScript(string $head): bool
    {
        $lead = ltrim(str_starts_with($head, "\xEF\xBB\xBF") ? substr($head, 3) : $head, " \t\r\n\x0B\x0C");

        return str_starts_with($lead, '#!') || preg_match('/^<\?(?:php\b|=|\s)/i', $lead) === 1;
    }

    private static function finfoRefuses(string $head): bool
    {
        if (!function_exists('finfo_open')) {
            return false;
        }

        $finfo = @finfo_open(FILEINFO_MIME_TYPE);

        if ($finfo === false) {
            return false;
        }

        $mime = @finfo_buffer($finfo, $head);

        return is_string($mime) && in_array($mime, self::PROGRAM_MIME, true);
    }

    private static function looksLikeSvg(string $head): bool
    {
        $pattern = '#^(?:\xEF\xBB\xBF)?\s*(?:<\?xml\b[^>]*\?>\s*)?(?:<!--.*?-->\s*|<!DOCTYPE[^>]*>\s*)*<svg[\s>]#is';

        if (preg_match($pattern, $head) === 1) {
            return true;
        }

        if (!function_exists('finfo_open')) {
            return false;
        }

        $finfo = @finfo_open(FILEINFO_MIME_TYPE);

        return $finfo !== false && @finfo_buffer($finfo, $head) === 'image/svg+xml';
    }

    private static function pictureExtension(string $head): ?string
    {
        if (str_starts_with($head, "\x89PNG\r\n\x1A\n")) {
            return 'png';
        }

        if (str_starts_with($head, "\xFF\xD8\xFF")) {
            return 'jpg';
        }

        if (str_starts_with($head, 'GIF87a') || str_starts_with($head, 'GIF89a')) {
            return 'gif';
        }

        if (str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP') {
            return 'webp';
        }

        return null;
    }

    private static function isHeif(string $head): bool
    {
        return substr($head, 4, 4) === 'ftyp' && in_array(substr($head, 8, 4), self::HEIF_BRANDS, true);
    }

    /**
     * Whether the whole file is UTF-8 text with no zero byte.
     *
     * It reads in pieces, so a 99 MB file does not have to fit in memory, and it carries an
     * unfinished character from one piece into the next.
     */
    private static function isUtf8Text(string $path): bool
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return false;
        }

        $carry = '';

        try {
            while (!feof($handle)) {
                $chunk = fread($handle, 65536);

                if ($chunk === false) {
                    return false;
                }

                if ($chunk === '') {
                    break;
                }

                if (str_contains($chunk, "\0")) {
                    return false;
                }

                [$whole, $carry] = self::splitUnfinished($carry . $chunk);

                if ($whole !== '' && preg_match('//u', $whole) !== 1) {
                    return false;
                }
            }

            return $carry === '';
        } finally {
            fclose($handle);
        }
    }

    /**
     * Split off a multi-byte character that is cut short at the end of a piece.
     *
     * @return array{0: string, 1: string} The complete part, and the bytes to put in front of
     *                                     the next piece.
     */
    private static function splitUnfinished(string $buffer): array
    {
        $length = strlen($buffer);

        for ($back = 1; $back <= 3 && $back <= $length; $back++) {
            $byte = ord($buffer[$length - $back]);

            if (($byte & 0xC0) === 0x80) {
                continue;
            }

            $needed = $byte >= 0xF0 ? 4 : ($byte >= 0xE0 ? 3 : ($byte >= 0xC0 ? 2 : 1));

            if ($needed > $back) {
                return [substr($buffer, 0, $length - $back), substr($buffer, $length - $back)];
            }

            break;
        }

        return [$buffer, ''];
    }

    /** The extension for a text file: from the declared type, then the name, else `txt`. */
    private static function textExtension(string $declared, string $nameExt): string
    {
        return self::TEXT_TYPES[$declared] ?? self::TEXT_NAMES[$nameExt] ?? 'txt';
    }

    private static function nameExtension(string $name): string
    {
        $dot = strrpos($name, '.');

        return $dot === false ? '' : strtolower(substr($name, $dot + 1));
    }

    // --------------------------------------------------------------------- keeping --

    /**
     * Put a judged file into the output directory under a generated name.
     *
     * @param array{kind: string, ext: string} $verdict
     * @return Accepted|array{reason: string}
     */
    private function store(
        string $path,
        array $verdict,
        string $display,
        string $outDir,
        string $prefix,
        int &$counter,
        bool $consume
    ): array {
        $number = ++$counter;
        $target = rtrim($outDir, '/\\') . '/' . $prefix . $number . '.' . $verdict['ext'];
        $textPath = null;

        if ($verdict['kind'] === self::KIND_DOCX) {
            $textPath = $target . '.txt';
            $why = '';
            $text = $this->docxText($path, $why);

            if ($text === null) {
                return ['reason' => $why];
            }

            if (file_put_contents($textPath, $text) === false) {
                return ['reason' => 'the file could not be stored'];
            }

            @chmod($textPath, 0600);
        }

        $moved = $consume ? @rename($path, $target) : @copy($path, $target);

        if (!$moved) {
            if ($textPath !== null) {
                @unlink($textPath);
            }

            return ['reason' => 'the file could not be stored'];
        }

        @chmod($target, 0600);
        clearstatcache(true, $target);

        return [
            'display_name' => $display,
            'ext' => $verdict['ext'],
            'kind' => $verdict['kind'],
            'path' => $target,
            'bytes' => (int) filesize($target),
            'sha256' => (string) hash_file('sha256', $target),
            'text_path' => $textPath,
        ];
    }

    /**
     * The words of a Word document, as plain text, or null when the document is too large.
     *
     * Paragraph ends become new lines and tab characters become tabs. The rest of the markup is
     * dropped and the entities decoded. Headers, footers, comments and tracked deletions are in
     * other parts and not included. Only `word/document.xml` is read, and no more than the limit.
     *
     * @param string $reason Set to the sentence for the person when the result is null.
     */
    private function docxText(string $path, string &$reason): ?string
    {
        $zip = new ZipArchive();
        $reason = 'that Word document could not be read. Save it as PDF.';

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return null;
        }

        try {
            $xml = $zip->getFromName('word/document.xml', self::MAX_DOCX_XML_BYTES + 1);
        } finally {
            $zip->close();
        }

        if (!is_string($xml)) {
            return null;
        }

        if (strlen($xml) > self::MAX_DOCX_XML_BYTES) {
            $reason = 'that Word document is too large to read. Save it as PDF.';

            return null;
        }

        $xml = preg_replace(['#</w:p>#', '#<w:tab\s*/>#', '#<w:(?:br|cr)\b[^>]*/>#'], ["\n", "\t", "\n"], $xml) ?? $xml;
        $text = html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
        $text = (string) preg_replace("/\n{3,}/", "\n\n", mb_scrub($text, 'UTF-8'));

        return trim($text) . "\n";
    }

    // ------------------------------------------------------------------- expanding --

    /**
     * Keep the files inside a zip.
     *
     * Members are read into memory a bounded amount at a time and written under generated
     * names. A member's own path is never used to write anything, so a hostile name such as
     * `../../x` has nothing to climb out of; names that try are skipped anyway.
     *
     * @param list<Accepted> $accepted
     * @param list<Refusal>  $refused
     */
    private function expand(
        string $path,
        string $zipName,
        string $outDir,
        string $prefix,
        int &$counter,
        array &$accepted,
        array &$refused
    ): void {
        $zip = new ZipArchive();

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            $refused[] = self::refusal($zipName, 'that does not look like a valid zip file');

            return;
        }

        $problems = [];
        $stored = 0;
        $storedBytes = 0;
        $examined = 0;
        $entries = min($zip->numFiles, self::MAX_ENTRIES_SCANNED);

        try {
            for ($index = 0; $index < $entries; $index++) {
                $stat = $zip->statIndex($index);

                if ($stat === false || self::skipSilently((string) $stat['name'])) {
                    continue;
                }

                // A real member is left over, so say so. Entries that are skipped silently do
                // not count, and neither do refused ones, which never used up a place.
                if ($stored >= self::MAX_MEMBERS_STORED) {
                    $problems[] = self::refusal(
                        $zipName,
                        'only the first ' . self::MAX_MEMBERS_STORED . ' files in the zip were used'
                    );

                    break;
                }

                $member = self::cleanName((string) $stat['name']);
                $label = $zipName . '/' . $member;
                $size = (int) $stat['size'];

                if ($size > self::MAX_MEMBER_BYTES) {
                    $problems[] = self::refusal($label, self::MEMBER_TOO_LARGE);

                    continue;
                }

                if ($examined + $size > self::MAX_EXAMINED_BYTES) {
                    $problems[] = self::refusal($zipName, 'the zip is too large to unpack, so the rest was left out');

                    break;
                }

                // One byte more than the limit: a zip that lies about a member's size cannot
                // make this read more, and a member that fills it is skipped, never cut short.
                $data = $zip->getFromIndex($index, self::MAX_MEMBER_BYTES + 1);

                if (!is_string($data)) {
                    $problems[] = self::refusal(
                        $label,
                        'that file could not be read from the zip (is it password protected?)'
                    );

                    continue;
                }

                $examined += strlen($data);

                if (strlen($data) > self::MAX_MEMBER_BYTES) {
                    $problems[] = self::refusal($label, self::MEMBER_TOO_LARGE);

                    continue;
                }

                if ($storedBytes + strlen($data) > self::MAX_FILE_BYTES) {
                    $problems[] = self::refusal(
                        $zipName,
                        'the zip holds more than 99 MB of files, so the rest was left out'
                    );

                    break;
                }

                $temporary = rtrim($outDir, '/\\') . '/' . $prefix . 'member-' . bin2hex(random_bytes(6));

                if (file_put_contents($temporary, $data) === false) {
                    $problems[] = self::refusal($label, 'the file could not be stored');

                    continue;
                }

                unset($data);

                $verdict = $this->classify($temporary, '', self::nameExtension($member), true);

                if (isset($verdict['reason'])) {
                    @unlink($temporary);
                    $problems[] = self::refusal($label, $verdict['reason']);

                    continue;
                }

                $kept = $this->store($temporary, $verdict, $label, $outDir, $prefix, $counter, true);

                if (isset($kept['reason'])) {
                    @unlink($temporary);
                    $problems[] = self::refusal($label, $kept['reason']);

                    continue;
                }

                $accepted[] = $kept;
                $stored++;
                $storedBytes += $kept['bytes'];
            }
        } finally {
            $zip->close();
        }

        if ($accepted === []) {
            array_unshift($problems, self::refusal($zipName, self::ZIP_HAS_NOTHING));
        }

        array_push($refused, ...$problems);
    }

    /**
     * One file that was left out, and why.
     *
     * @return Refusal
     */
    private static function refusal(string $displayName, string $reason): array
    {
        return ['display_name' => $displayName, 'reason' => $reason];
    }

    /**
     * Entries that are skipped without a word: folders, the clutter a Mac adds, and names that
     * would climb out of the folder they are in or start somewhere else.
     */
    private static function skipSilently(string $name): bool
    {
        $name = str_replace('\\', '/', $name);

        if ($name === '' || str_ends_with($name, '/') || str_contains($name, "\0")) {
            return true;
        }

        if ($name[0] === '/' || preg_match('#^[A-Za-z]:#', $name) === 1) {
            return true;
        }

        $depth = 0;
        $segments = explode('/', $name);

        foreach ($segments as $segment) {
            if (strcasecmp($segment, '__MACOSX') === 0) {
                return true;
            }

            if ($segment === '..') {
                $depth--;

                if ($depth < 0) {
                    return true;
                }

                continue;
            }

            if ($segment !== '' && $segment !== '.') {
                $depth++;
            }
        }

        $base = strtolower((string) end($segments));

        return $base === '.ds_store' || $base === 'thumbs.db';
    }
}
