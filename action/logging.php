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

    /** @inheritdoc */
    public function register(EventHandler $controller): void
    {
        // wiki page requests
        $controller->register_hook('ACTION_ACT_PREPROCESS', 'BEFORE', $this, 'logPageRequest');

        // media file requests
        $controller->register_hook('FETCH_MEDIA_STATUS', 'BEFORE', $this, 'logMediaRequest');
    }

    /**
     * Log a wiki page request.
     *
     * The event carries the action name. Button submits can still deliver it as
     * an array key, the same shape act_clean() guards against.
     */
    public function logPageRequest(Event $event, mixed $param): void
    {
        global $ID;

        $act = $event->data;
        if (is_array($act)) {
            [$act] = array_keys($act);
        }

        $this->write('page', (string)$ID, is_scalar($act) ? (string)$act : 'show');
    }

    /**
     * Log a media file request.
     */
    public function logMediaRequest(Event $event, mixed $param): void
    {
        $media = is_array($event->data) ? ($event->data['media'] ?? '') : '';

        $this->write('media', is_scalar($media) ? (string)$media : '', 'media');
    }

    /**
     * Assemble the record and hand it to the log facility.
     */
    private function write(string $type, string $id, string $act): void
    {
        if (!$this->getConf('enabled')) return;

        $record = new RequestRecord($this->context($type, $id, $act), $this->options());
        if ($record->isExcluded()) return;

        // a short summary as the message, the full record as the indented
        // details line below it; file and line have no meaning for a request
        Logger::getInstance(self::FACILITY)->log($record->message(), $record->details(), null, null);
    }

    /**
     * Collect everything about the current request that may be logged.
     */
    private function context(string $type, string $id, string $act): array
    {
        /* @var dokuwiki\Input\Input $INPUT */
        global $INPUT;

        $ip = clientIP(true);

        return [
            'type' => $type,
            // only ask who this is when the answer can change the outcome
            'admin' => $this->getConf('skip_admin') && auth_isadmin(),
            'id' => $id,
            'act' => $act,
            'ip' => $ip,
            'user' => $INPUT->server->str('REMOTE_USER'),
            // reverse DNS blocks the request, so only look it up when asked to
            'host' => $this->getConf('host_name') ? (string)gethostbyaddr($ip) : '',
            'query' => $INPUT->server->str('QUERY_STRING'),
            'ua' => $INPUT->server->str('HTTP_USER_AGENT'),
        ];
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
