<?php

namespace dokuwiki\plugin\logged;

/**
 * A single request, as it will appear in the log.
 *
 * Deliberately free of globals, superglobals and filesystem access: the caller
 * collects the request context, this class decides which parts of it get logged
 * and how they are phrased. That boundary is what makes the interesting logic
 * testable without booting DokuWiki.
 *
 * @license GPL 2 http://www.gnu.org/licenses/gpl-2.0.html
 */
final class RequestRecord
{
    /**
     * Switchable fields, as "config setting" => "key in the logged JSON".
     *
     * The context array uses the same keys as the JSON, so a setting also names
     * the context entry it reads. Order here is the order in the JSON.
     */
    private const OPTIONAL_FIELDS = [
        'ip' => 'ip',
        'user' => 'user',
        'host_name' => 'host',
        'query_string' => 'query',
        'user_agent' => 'ua',
    ];

    public const MAX_ACT = 128;
    public const MAX_ID = 512;
    public const MAX_QUERY = 1024;
    public const MAX_UA = 512;

    /** Query parameter keys whose values carry secrets and must be redacted */
    private const SENSITIVE_QUERY_KEYS = [
        'pwauth',
        'sectok',
        'tok',
        'p',
        'pass',
        'passchk',
        'oldpass',
        'newpass',
        'password',
        'token',
        'code',
        'key',
        'secret',
        'sig',
        'signature',
        'auth',
    ];

    /** Page-scoped content actions where ns_exclude applies (never wiki-wide security actions) */
    private const PAGE_SCOPED_ACTIONS = [
        'show',
        'revisions',
        'diff',
        'backlink',
        'source',
        'edit',
        'save',
        'preview',
        'draft',
        'revert',
        'subscribe',
        'unsubscribe',
        'conflict',
        'locked',
        'recover',
        'draftdel',
    ];

    /** Stands in for the user in the message when nobody is logged in */
    private const ANONYMOUS = 'anonymous';

    /** Request types logged when log_types is missing entirely */
    private const DEFAULT_TYPES = 'page,media';

    /** Regex delimiter for ns_exclude, matching config's SettingRegex */
    private const EXCLUDE_DELIMITER = '/';

    /** Regex flags for ns_exclude, matching config's SettingRegex */
    private const EXCLUDE_FLAGS = 'ui';

    /**
     * @param array $context Request data: type, admin, id, act, ip, user, host, query, ua, status
     * @param array $options Plugin configuration: the toggles above, log_types,
     *                       skip_admin and ns_exclude
     */
    public function __construct(
        private readonly array $context,
        private readonly array $options
    ) {
    }

    /**
     * Should this request be left out of the log?
     *
     * Every filtering rule lives here, so there is one place to look for the
     * answer to "why is this request not in my log".
     */
    public function isExcluded(): bool
    {
        return !self::isTypeLoggedFor($this->value('type'), $this->options)
            || $this->isSkippedAdmin()
            || self::isTargetExcluded(
                $this->value('type'),
                $this->value('act'),
                $this->value('id'),
                $this->options
            );
    }

    /**
     * Is this kind of request — a page view or a media fetch — logged at all?
     *
     * A missing setting falls back to logging both, so a gap in the config
     * cannot silently switch the whole log off. An empty one really does mean
     * neither, because that is an admin clearing both boxes on purpose.
     */
    public static function isTypeLoggedFor(string $type, array $options): bool
    {
        $raw = $options['log_types'] ?? self::DEFAULT_TYPES;
        if (!is_string($raw)) return true;

        $types = array_filter(array_map('trim', explode(',', $raw)));

        return in_array($type, $types, true);
    }

    /**
     * Is this an admin's request, on a wiki that would rather not log those?
     */
    private function isSkippedAdmin(): bool
    {
        return $this->enabled('skip_admin') && !empty($this->context['admin']);
    }

    /**
     * Does this request's target match the exclusion pattern?
     *
     * ns_exclude is a single regular expression, applied unanchored to the page
     * or local media id, so "playground" also covers "en:playground" and
     * "jp:playground". Wiki-wide security/auth/admin actions (admin, login,
     * search, media manager, etc.) and external media URLs are never excluded,
     * so passing ?id=<excluded> cannot evade audit logging.
     *
     * A pattern that does not compile cannot reach here through the config
     * manager, only through a hand-edited local.php. In that case we keep
     * logging: for an audit log, recording too much beats silently recording
     * nothing.
     */
    public static function isTargetExcluded(string $type, string $act, string $id, array $options): bool
    {
        $pattern = $options['ns_exclude'] ?? '';
        if (!is_string($pattern) || $pattern === '') return false;

        if ($type === 'page') {
            $normalizedAct = strtolower($act);
            $isPageScoped = in_array($normalizedAct, self::PAGE_SCOPED_ACTIONS, true)
                || str_starts_with($normalizedAct, 'export_');
            if (!$isPageScoped) {
                return false;
            }
        } elseif ($type === 'media') {
            if (preg_match('/^[a-z][a-z0-9+.-]*:\/\//i', $id) === 1) {
                return false;
            }
        }

        $regex = self::EXCLUDE_DELIMITER . $pattern . self::EXCLUDE_DELIMITER . self::EXCLUDE_FLAGS;

        return @preg_match($regex, $id) === 1;
    }

    /**
     * Redact sensitive query string parameter values in place.
     */
    public static function redactQuery(string $query, bool $redactUser = false): string
    {
        if ($query === '') {
            return '';
        }

        $prefix = '';
        if ($query[0] === '?') {
            $prefix = '?';
            $query = substr($query, 1);
        }

        if ($query === '') {
            return $prefix;
        }

        $sensitive = self::SENSITIVE_QUERY_KEYS;
        if ($redactUser) {
            $sensitive[] = 'u';
        }
        $nestedSensitive = array_values(array_filter(
            $sensitive,
            static fn(string $key): bool => strlen($key) > 1
        ));

        $parts = explode('&', $query);
        foreach ($parts as &$part) {
            $eqPos = strpos($part, '=');
            if ($eqPos === false) {
                continue;
            }
            $rawKey = substr($part, 0, $eqPos);
            $decodedKey = trim(urldecode($rawKey));
            $baseKey = strtolower(trim((string)preg_replace('/\[.*$/s', '', $decodedKey)));
            $isSensitive = in_array($baseKey, $sensitive, true);
            if (!$isSensitive && preg_match_all('/\[([^\]]+)\]/s', $decodedKey, $matches) > 0) {
                foreach ($matches[1] as $subKey) {
                    if (in_array(strtolower(trim($subKey)), $nestedSensitive, true)) {
                        $isSensitive = true;
                        break;
                    }
                }
            }
            if ($isSensitive) {
                $part = $rawKey . '=[REDACTED]';
            }
        }
        unset($part);

        return $prefix . implode('&', $parts);
    }

    /**
     * A one-line summary of the request, for the log's message column.
     *
     * Reads as who did what to which page: "bob edit wiki:syntax". Kept to
     * those three things, which is what makes a log skimmable; everything else
     * is a keystroke away in the details line below it.
     *
     * The user is named only while the user setting is on, so switching that
     * off really does keep names out of the log rather than moving them from
     * the details to the message.
     */
    public function message(): string
    {
        $parts = [];

        if ($this->enabled('user')) {
            $user = self::sanitizeToken($this->value('user'));
            $parts[] = $user !== '' ? $user : self::ANONYMOUS;
        }
        $parts[] = self::sanitizeToken(self::capBytes($this->value('act'), self::MAX_ACT));
        $parts[] = self::sanitizeToken(self::capBytes($this->value('id'), self::MAX_ID));

        return implode(' ', array_filter($parts, static fn($part) => $part !== ''));
    }

    /**
     * The full record as a compact JSON object, for the log's details line.
     *
     * Compact rather than pretty printed: this log gets an entry per request,
     * so the details stay a single line. That keeps the file to two lines per
     * request and leaves the indented lines readable as a stream of JSON.
     *
     * Returns null if the record cannot be encoded, in which case the message
     * is still worth logging on its own.
     */
    public function details(): ?string
    {
        $json = json_encode(
            $this->fields(),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );

        return $json === false ? null : $json;
    }

    /**
     * The fields to log, in a stable order.
     */
    private function fields(): array
    {
        $fields = [
            'id' => self::capBytes($this->value('id'), self::MAX_ID),
            'act' => self::capBytes($this->value('act'), self::MAX_ACT),
        ];

        foreach (self::OPTIONAL_FIELDS as $setting => $key) {
            if ($this->enabled($setting)) {
                $val = $this->value($key);
                if ($key === 'query') {
                    $val = self::redactQuery($val, !$this->enabled('user'));
                    $val = self::capBytes($val, self::MAX_QUERY);
                } elseif ($key === 'ua') {
                    $val = self::capBytes($val, self::MAX_UA);
                }
                $fields[$key] = $val;
            }
        }

        if (isset($this->context['status']) && is_numeric($this->context['status'])) {
            $fields['status'] = (int)$this->context['status'];
        }

        return $fields;
    }

    /**
     * Strip ASCII control characters so summary tokens stay single-line and tab-free.
     */
    private static function sanitizeToken(string $text): string
    {
        return trim((string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text));
    }

    /**
     * Truncate a string to at most $max bytes on a valid UTF-8 boundary.
     */
    private static function capBytes(string $text, int $max): string
    {
        if (strlen($text) <= $max) {
            return $text;
        }
        if (class_exists(\dokuwiki\Utf8\Clean::class)) {
            return substr($text, 0, \dokuwiki\Utf8\Clean::correctIdx($text, $max, false));
        }
        return mb_strcut($text, 0, $max, 'UTF-8');
    }

    /**
     * Read a context entry as a string.
     */
    private function value(string $key): string
    {
        $value = $this->context[$key] ?? '';

        return is_scalar($value) ? (string)$value : '';
    }

    /**
     * Is a field switched on?
     *
     * Settings that have been through the config manager come back as strings,
     * so this deliberately compares loosely rather than against the integer 1.
     */
    private function enabled(string $setting): bool
    {
        return (bool)($this->options[$setting] ?? false);
    }
}
