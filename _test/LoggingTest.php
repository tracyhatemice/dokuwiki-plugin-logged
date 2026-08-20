<?php

namespace dokuwiki\plugin\logged\test;

use dokuwiki\Extension\Event;
use dokuwiki\Logger;
use dokuwiki\plugin\config\core\Setting\SettingRegex;
use DokuWikiTest;

/**
 * Tests the action component against a real DokuWiki, which is what proves the
 * plugin is discovered under its own name, that its hooks fire, and that the
 * native log facility receives what we think it does.
 *
 * @group plugin_logged
 * @group plugins
 */
class LoggingTest extends DokuWikiTest
{
    protected $pluginsEnabled = ['logged'];

    public function setUp(): void
    {
        parent::setUp();

        global $conf;
        $conf['plugin']['logged'] = [
            'enabled' => 1,
            'ip' => 1,
            'user' => 1,
            'host_name' => 0,
            'query_string' => 1,
            'user_agent' => 1,
            'ns_exclude' => '',
        ];

        @unlink($this->logfile());
    }

    protected function logfile(): string
    {
        return Logger::getInstance('logged')->getLogfile();
    }

    /**
     * @return string[] the lines written to the log
     */
    protected function loggedLines(): array
    {
        if (!file_exists($this->logfile())) return [];

        return explode("\n", rtrim(file_get_contents($this->logfile()), "\n"));
    }

    protected function requestPage(string $id, string $act = 'show'): void
    {
        global $ID;
        $ID = $id;

        $event = new Event('ACTION_ACT_PREPROCESS', $act);
        $event->advise_before();
    }

    protected function requestMedia(string $media): void
    {
        $data = ['media' => $media, 'status' => 200];

        (new Event('FETCH_MEDIA_STATUS', $data))->advise_before();
    }

    public function testPluginIsLoadedUnderItsOwnName()
    {
        $this->assertNotNull(plugin_load('action', 'logged_logging'));
    }

    public function testLogsIntoTheLoggedFacility()
    {
        global $conf;

        $this->assertSame(
            $conf['logdir'] . '/logged/' . date('Y-m-d') . '.log',
            $this->logfile()
        );
    }

    public function testPageRequestIsLoggedAsASummaryAndADetailLine()
    {
        $this->requestPage('wiki:syntax', 'edit');

        $lines = $this->loggedLines();
        $this->assertCount(2, $lines);

        // the summary line: timestamp, an empty source column, the message
        [$datetime, $source, $message] = explode("\t", $lines[0]);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $datetime);
        $this->assertSame('', $source, 'file and line are not meaningful for a request');
        $this->assertSame('edit wiki:syntax', $message);

        // the detail line, indented by two spaces as the log viewer expects
        $this->assertStringStartsWith('  ', $lines[1]);
        $this->assertSame(
            [
                'id' => 'wiki:syntax',
                'act' => 'edit',
                'ip' => '172.17.18.19',
                'user' => '',
                'query' => '?id=',
                'ua' => 'Mozilla/5.0 (X11; OpenBSD amd64; rv:11.0) Gecko/20100101 Firefox/11.0',
            ],
            json_decode(substr($lines[1], 2), true, 512, JSON_THROW_ON_ERROR)
        );
    }

    /**
     * Two lines per request, not the nine that pretty printed details would
     * cost, and the indented lines stay readable as a stream of JSON.
     */
    public function testEachRequestCostsExactlyTwoLines()
    {
        $this->requestPage('wiki:syntax');
        $this->requestPage('wiki:dokuwiki');
        $this->requestMedia('wiki:logo.png');

        $lines = $this->loggedLines();
        $this->assertCount(6, $lines);

        $details = array_values(array_filter($lines, fn($line) => str_starts_with($line, '  ')));
        $this->assertCount(3, $details);
        $this->assertSame(
            ['wiki:syntax', 'wiki:dokuwiki', 'wiki:logo.png'],
            array_map(fn($line) => json_decode(substr($line, 2), true)['id'], $details)
        );
    }

    public function testLoggedInUserIsRecorded()
    {
        global $INPUT;
        $INPUT->server->set('REMOTE_USER', 'testuser');

        $this->requestPage('wiki:syntax');

        $this->assertSame('testuser', $this->decodeOnlyLine()['user']);
    }

    public function testMediaRequestIsLogged()
    {
        $this->requestMedia('wiki:dokuwiki-128.png');

        $fields = $this->decodeOnlyLine();
        $this->assertSame('wiki:dokuwiki-128.png', $fields['id']);
        $this->assertSame('media', $fields['act']);
    }

    public function testActionGivenAsArrayKeyIsRecorded()
    {
        global $ID;
        $ID = 'wiki:syntax';

        $act = ['save' => 'Save'];
        (new Event('ACTION_ACT_PREPROCESS', $act))->advise_before();

        $this->assertSame('save', $this->decodeOnlyLine()['act']);
    }

    public function testExcludedNamespaceIsNotLogged()
    {
        global $conf;
        $conf['plugin']['logged']['ns_exclude'] = '^wiki:';

        $this->requestPage('wiki:syntax');
        $this->requestPage('playground:test');

        $this->assertSame('show playground:test', $this->onlyMessage());
    }

    /**
     * The old plugin matched exclusions against the query string, which is empty
     * on rewritten URLs. Matching the resolved page id works either way.
     */
    public function testExclusionWorksWithUrlRewritingEnabled()
    {
        global $conf, $INPUT;
        $conf['plugin']['logged']['ns_exclude'] = '^wiki:';
        $INPUT->server->set('QUERY_STRING', '');

        $this->requestPage('wiki:syntax');

        $this->assertSame([], $this->loggedLines());
    }

    public function testNothingIsLoggedWhenDisabled()
    {
        global $conf;
        $conf['plugin']['logged']['enabled'] = 0;

        $this->requestPage('wiki:syntax');
        $this->requestMedia('wiki:dokuwiki-128.png');

        $this->assertSame([], $this->loggedLines());
    }

    public function testDisabledFieldsAreNotWritten()
    {
        global $conf;
        $conf['plugin']['logged'] = ['enabled' => 1] + array_fill_keys(
            ['ip', 'user', 'host_name', 'query_string', 'user_agent'],
            0
        ) + ['ns_exclude' => ''];

        $this->requestPage('wiki:syntax');

        $this->assertSame('show wiki:syntax', $this->onlyMessage());
        $this->assertSame(['id' => 'wiki:syntax', 'act' => 'show'], $this->decodeOnlyLine());
    }

    /**
     * A hostile user agent must not be able to forge extra log entries.
     */
    public function testHeaderInjectionCannotForgeALine()
    {
        global $INPUT;
        $INPUT->server->set(
            'HTTP_USER_AGENT',
            "x\n" . date('Y-m-d H:i:s') . "\t10.0.0.1\t{\"id\":\"forged\"}"
        );

        $this->requestPage('wiki:syntax');

        $this->assertCount(2, $this->loggedLines());
        $this->assertSame('wiki:syntax', $this->decodeOnlyLine()['id']);
    }

    /**
     * The old plugin read $_SERVER directly, so it warned on every request
     * without a query string, user agent or remote address -- which is every
     * request made from the CLI, as the indexer and cron jobs do. PHPUnit turns
     * those warnings into errors, so simply logging cleanly here is the test.
     */
    public function testRequestWithoutServerVariablesIsLoggedCleanly()
    {
        global $INPUT;
        foreach (['QUERY_STRING', 'HTTP_USER_AGENT', 'REMOTE_ADDR'] as $key) {
            $INPUT->server->remove($key);
        }

        $this->requestPage('wiki:syntax');

        $this->assertSame(
            [
                'id' => 'wiki:syntax',
                'act' => 'show',
                'ip' => '0.0.0.0', // DokuWiki's fallback for an unknown address
                'user' => '',
                'query' => '',
                'ua' => '',
            ],
            $this->decodeOnlyLine()
        );
    }

    /**
     * One pattern has to cover every language namespace the translation plugin
     * creates, including ones added after the pattern was written.
     */
    public function testOnePatternExcludesEveryTranslationLanguage()
    {
        global $conf;
        $conf['plugin']['logged']['ns_exclude'] = '^[a-z]{2}:playground(:|$)';

        $this->requestPage('en:playground');
        $this->requestPage('jp:playground');
        $this->requestPage('de:playground:sub');
        $this->requestPage('en:wiki:syntax');

        $this->assertSame('en:wiki:syntax', $this->decodeOnlyLine()['id']);
    }

    /**
     * The pattern the config manager accepts must be the pattern that runs.
     */
    public function testConfigManagerValidatesTheSamePattern()
    {
        $setting = new SettingRegex('plugin____logged____ns_exclude');

        $this->assertTrue($setting->update('^[a-z]{2}:playground(:|$)'));
        $this->assertFalse($setting->hasError());

        $this->assertFalse($setting->update('(unclosed'));
        $this->assertTrue($setting->hasError());
    }

    /**
     * The decoded details of the single request expected in the log.
     */
    protected function decodeOnlyLine(): array
    {
        $lines = $this->loggedLines();
        $this->assertCount(2, $lines);
        $this->assertStringStartsWith('  ', $lines[1]);

        return json_decode(substr($lines[1], 2), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * The message of the single request expected in the log.
     */
    protected function onlyMessage(): string
    {
        $lines = $this->loggedLines();
        $this->assertCount(2, $lines);

        return explode("\t", $lines[0])[2];
    }
}
