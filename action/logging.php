<?php

/**
 * DokuWiki Plugin logged (Action Component)
 *
 * Records every page and media request through DokuWiki's own logging
 * facility, which handles daily rotation, the $conf['dontlog'] kill switch
 * and — by way of the bundled logviewer plugin — the admin interface.
 *
 * @license GPL 2 http://www.gnu.org/licenses/gpl-2.0.html
 * @author  Jens Brokfeld <geofreak.de@gmail.com>
 */

use dokuwiki\Extension\ActionPlugin;
use dokuwiki\Extension\Event;
use dokuwiki\Extension\EventHandler;
use dokuwiki\Logger;
use dokuwiki\plugin\logged\RequestRecord;

// must be run within Dokuwiki
if (!defined('DOKU_INC')) die();

class action_plugin_logged_logging extends ActionPlugin
{
    /** The log facility, and so also the directory name below $conf['logdir'] */
    public const FACILITY = 'logged';

    /** Track single-request ActionRouter transitions without breaking synthetic unit tests */
    private bool $requestActive = false;
    private bool $pageLogged = false;

    /** @inheritdoc */
    public function register(EventHandler $controller): void
    {
        // track real HTTP page request boundaries to avoid duplicate ActionRouter transition entries
        $controller->register_hook('DOKUWIKI_STARTED', 'BEFORE', $this, 'onRequestStart');
        $controller->register_hook('DOKUWIKI_DONE', 'AFTER', $this, 'onRequestDone');

        // wiki page requests
        $controller->register_hook('ACTION_ACT_PREPROCESS', 'BEFORE', $this, 'logPageRequest');

        // media file requests
        $controller->register_hook('FETCH_MEDIA_STATUS', 'BEFORE', $this, 'logMediaRequest');
    }

    /**
     * Mark the start of a real DokuWiki page request.
     */
    public function onRequestStart(Event $event, mixed $param): void
    {
        $this->requestActive = true;
        $this->pageLogged = false;
    }

    /**
     * Reset request-boundary tracking after DokuWiki finishes handling the request.
     */
    public function onRequestDone(Event $event, mixed $param): void
    {
        $this->requestActive = false;
        $this->pageLogged = false;
    }

    /**
     * Log a wiki page request.
     */
    public function logPageRequest(Event $event, mixed $param): void
    {
        global $ID;

        if ($this->requestActive) {
            if ($this->pageLogged) {
                return;
            }
            $this->pageLogged = true;
        }

        $act = (is_string($event->data) || (is_array($event->data) && $event->data !== []))
            ? act_clean($event->data)
            : 'show';

        $this->write('page', (string)$ID, $act);
    }

    /**
     * Log a media file request.
     */
    public function logMediaRequest(Event $event, mixed $param): void
    {
        $media = is_array($event->data) ? ($event->data['media'] ?? '') : '';
        $status = (is_array($event->data) && isset($event->data['status']) && is_numeric($event->data['status']))
            ? (int)$event->data['status']
            : null;

        $this->write('media', is_scalar($media) ? (string)$media : '', 'media', $status);
    }

    /**
     * Assemble the record and hand it to the log facility.
     *
     * Short-circuits in cheapest-first order before collecting IP/UA/query/DNS.
     */
    private function write(string $type, string $id, string $act, ?int $status = null): void
    {
        if (!$this->getConf('enabled')) return;

        $logger = Logger::getInstance(self::FACILITY);
        if (!$logger->isLogging()) return;

        $options = $this->options();
        if (!RequestRecord::isTypeLoggedFor($type, $options)) return;
        if (RequestRecord::isTargetExcluded($type, $act, $id, $options)) return;

        $isAdmin = $this->getConf('skip_admin') && auth_isadmin();
        if ($isAdmin) return;

        $record = new RequestRecord($this->context($type, $id, $act, $isAdmin, $status), $options);

        // a short summary as the message, the full record as the indented
        // details line below it; file and line have no meaning for a request
        $logger->log($record->message(), $record->details(), null, null);
    }

    /**
     * Collect everything about the current request that may be logged.
     */
    private function context(string $type, string $id, string $act, bool $isAdmin, ?int $status = null): array
    {
        /* @var dokuwiki\Input\Input $INPUT */
        global $INPUT;
        global $conf;

        $lookupHost = (bool)$this->getConf('host_name') && !empty($conf['dnslookups']);
        $needIp = (bool)$this->getConf('ip') || $lookupHost;
        $ip = $needIp ? clientIP(true) : '';

        $host = '';
        if (
            $lookupHost
            && $ip !== ''
            && $ip !== '0.0.0.0'
            && $ip !== '::'
            && filter_var($ip, FILTER_VALIDATE_IP) !== false
        ) {
            $resolved = @gethostbyaddr($ip);
            if (is_string($resolved)) {
                $host = $resolved;
            }
        }

        $context = [
            'type' => $type,
            'admin' => $isAdmin,
            'id' => $id,
            'act' => $act,
            'ip' => $ip,
            'user' => $this->getConf('user') ? $INPUT->server->str('REMOTE_USER') : '',
            'host' => $host,
            'query' => $this->getConf('query_string') ? $INPUT->server->str('QUERY_STRING') : '',
            'ua' => $this->getConf('user_agent') ? $INPUT->server->str('HTTP_USER_AGENT') : '',
        ];
        if ($status !== null) {
            $context['status'] = $status;
        }

        return $context;
    }

    /**
     * The settings RequestRecord needs, read through getConf() so defaults apply.
     */
    private function options(): array
    {
        return [
            'log_types' => $this->getConf('log_types'),
            'skip_admin' => $this->getConf('skip_admin'),
            'ip' => $this->getConf('ip'),
            'user' => $this->getConf('user'),
            'host_name' => $this->getConf('host_name'),
            'query_string' => $this->getConf('query_string'),
            'user_agent' => $this->getConf('user_agent'),
            'ns_exclude' => $this->getConf('ns_exclude'),
        ];
    }
}
