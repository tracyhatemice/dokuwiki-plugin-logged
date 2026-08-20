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

    /** Stands in for the user in the message when nobody is logged in */
    private const ANONYMOUS = 'anonymous';

    /** Request types logged when log_types is missing entirely */
    private const DEFAULT_TYPES = 'page,media';

    /** Regex delimiter for ns_exclude, matching config's SettingRegex */
    private const EXCLUDE_DELIMITER = '/';

    /** Regex flags for ns_exclude, matching config's SettingRegex */
    private const EXCLUDE_FLAGS = 'ui';

    /**
     * @param array $context Request data: type, admin, id, act, ip, user, host, query, ua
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
        return !$this->isTypeLogged()
            || $this->isSkippedAdmin()
            || $this->matchesExcludePattern();
    }

    /**
     * Is this kind of request — a page view or a media fetch — logged at all?
     *
     * A missing setting falls back to logging both, so a gap in the config
     * cannot silently switch the whole log off. An empty one really does mean
     * neither, because that is an admin clearing both boxes on purpose.
     */
    private function isTypeLogged(): bool
    {
        $raw = $this->options['log_types'] ?? self::DEFAULT_TYPES;
        if (!is_string($raw)) return true;

        $types = array_filter(array_map('trim', explode(',', $raw)));

        return in_array($this->value('type'), $types, true);
    }

    /**
     * Is this an admin's request, on a wiki that would rather not log those?
     */
    private function isSkippedAdmin(): bool
    {
        return $this->enabled('skip_admin') && !empty($this->context['admin']);
    }

    /**
     * Does this request's page match the exclusion pattern?
     *
     * ns_exclude is a single regular expression, applied unanchored to the page
     * id, so "playground" also covers "en:playground" and "jp:playground" as the
     * translation plugin creates them. Delimiter and flags match what the config
     * manager validates the setting with, so what passes there is what runs here.
     *
     * A pattern that does not compile cannot reach here through the config
     * manager, only through a hand-edited local.php. In that case we keep
     * logging: for an audit log, recording too much beats silently recording
     * nothing.
     */
    private function matchesExcludePattern(): bool
    {
        $pattern = $this->options['ns_exclude'] ?? '';
        if (!is_string($pattern) || $pattern === '') return false;

        $regex = self::EXCLUDE_DELIMITER . $pattern . self::EXCLUDE_DELIMITER . self::EXCLUDE_FLAGS;

        return @preg_match($regex, $this->value('id')) === 1;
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
            $parts[] = $this->value('user') ?: self::ANONYMOUS;
        }
        $parts[] = $this->value('act');
        $parts[] = $this->value('id');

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
            'id' => $this->value('id'),
            'act' => $this->value('act'),
        ];

        foreach (self::OPTIONAL_FIELDS as $setting => $key) {
            if ($this->enabled($setting)) {
                $fields[$key] = $this->value($key);
            }
        }

        return $fields;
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
