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

        global $conf, $auth, $USERINFO;
        $conf['superuser'] = 'adminuser';
        $auth = new \dokuwiki\test\mock\AuthPlugin();
        $USERINFO = null;

        $conf['plugin']['logged'] = [
            'enabled' => 1,
            'log_types' => 'page,media',
            'skip_admin' => 0,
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

    /**
     * Log a user in, as DokuWiki does: the name in $INPUT, the groups in
     * $USERINFO. Without the groups, auth_ismanager() falls back to querying
     * the auth backend for them.
     */
    protected function loginAs(string $user, array $groups = ['user']): void
    {
        global $INPUT, $USERINFO;

        $INPUT->server->set('REMOTE_USER', $user);
        $USERINFO = ['grps' => $groups];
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
        $this->assertSame('anonymous edit wiki:syntax', $message);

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
        $this->loginAs('testuser');

        $this->requestPage('wiki:syntax', 'edit');

        $this->assertSame('testuser edit wiki:syntax', $this->onlyMessage());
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

        $this->assertSame('anonymous show playground:test', $this->onlyMessage());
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

    public function testMediaLoggingCanBeSwitchedOff()
    {
        global $conf;
        $conf['plugin']['logged']['log_types'] = 'page';

        $this->requestMedia('wiki:logo.png');
        $this->assertSame([], $this->loggedLines());

        $this->requestPage('wiki:syntax');
        $this->assertSame('anonymous show wiki:syntax', $this->onlyMessage());
    }

    public function testPageLoggingCanBeSwitchedOff()
    {
        global $conf;
        $conf['plugin']['logged']['log_types'] = 'media';

        $this->requestPage('wiki:syntax');
        $this->assertSame([], $this->loggedLines());

        $this->requestMedia('wiki:logo.png');
        $this->assertSame('anonymous media wiki:logo.png', $this->onlyMessage());
    }

    public function testNeitherTypeLogsNothing()
    {
        global $conf;
        $conf['plugin']['logged']['log_types'] = '';

        $this->requestPage('wiki:syntax');
        $this->requestMedia('wiki:logo.png');

        $this->assertSame([], $this->loggedLines());
    }

    public function testAdminRequestsAreSkipped()
    {
        global $conf;
        $conf['plugin']['logged']['skip_admin'] = 1;
        $this->loginAs('adminuser');

        $this->assertTrue(auth_isadmin(), 'the test user must really be an admin');

        $this->requestPage('wiki:syntax');
        $this->requestMedia('wiki:logo.png');

        $this->assertSame([], $this->loggedLines());
    }

    public function testOrdinaryUsersAreStillLoggedWhenAdminsAreSkipped()
    {
        global $conf;
        $conf['plugin']['logged']['skip_admin'] = 1;
        $this->loginAs('bob');

        $this->assertFalse(auth_isadmin());

        $this->requestPage('wiki:syntax');

        $this->assertSame('bob', $this->decodeOnlyLine()['user']);
    }

    public function testAdminRequestsAreLoggedWhileTheSettingIsOff()
    {
        $this->loginAs('adminuser');

        $this->requestPage('wiki:syntax');

        $this->assertSame('adminuser', $this->decodeOnlyLine()['user']);
    }

    public function testDontLogSkipsLogging()
    {
        global $conf;
        $conf['dontlog'] = 'logged';
        // Reload logger instance so it picks up updated $conf['dontlog']
        $logger = Logger::getInstance('logged');
        $ref = new \ReflectionProperty(Logger::class, 'isLogging');
        $ref->setValue($logger, false);

        try {
            $this->requestPage('wiki:syntax');
            $this->requestMedia('wiki:logo.png');
            $this->assertSame([], $this->loggedLines());
        } finally {
            $ref->setValue($logger, true);
            $conf['dontlog'] = '';
        }
    }

    public function testMediaRequestRecordsHttpStatus()
    {
        $data = ['media' => 'wiki:secret.png', 'status' => 403];
        (new Event('FETCH_MEDIA_STATUS', $data))->advise_before();

        $fields = $this->decodeOnlyLine();
        $this->assertSame('wiki:secret.png', $fields['id']);
        $this->assertSame(403, $fields['status'] ?? null);
    }

    public function testActionRouterTransitionsLogOnlyOncePerHttpRequest()
    {
        global $AUTH_ACL, $conf;
        $conf['useacl'] = 1;
        $AUTH_ACL = [
            "*               @ALL           0\n",
        ];

        $request = new \TestRequest();
        $request->get(['id' => 'private:secret']);

        // show -> denied transition must produce exactly 1 entry (2 lines), not 2 entries (4 lines)
        $lines = $this->loggedLines();
        $this->assertCount(2, $lines);
        $first = json_decode(substr($lines[1], 2), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('private:secret', $first['id']);
        $this->assertSame('show', $first['act']);

        // A second independent HTTP request must still log normally (onRequestDone reset state)
        $secondRequest = new \TestRequest();
        $secondRequest->get(['id' => 'private:second']);
        $linesAfterSecond = $this->loggedLines();
        $this->assertCount(4, $linesAfterSecond);
        $second = json_decode(substr($linesAfterSecond[3], 2), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('private:second', $second['id']);
        $this->assertSame('show', $second['act']);
    }

    public function testDnsLookupsDisabledSkipsReverseLookupAndEmptyArrayActDefaultsToShow()
    {
        global $conf, $ID, $INPUT;
        $conf['plugin']['logged']['host_name'] = 1;
        $conf['dnslookups'] = 0;
        $INPUT->server->set('REMOTE_ADDR', '127.0.0.1');
        $ID = 'wiki:syntax';

        $emptyAct = [];
        (new Event('ACTION_ACT_PREPROCESS', $emptyAct))->advise_before();

        $fields = $this->decodeOnlyLine();
        $this->assertSame('show', $fields['act']);
        $this->assertSame('', $fields['host']);
    }

    public function testActionIsNormalizedWithActCleanAndQuerySecretsRedactedEndToEnd()
    {
        global $INPUT;
        $INPUT->server->set('QUERY_STRING', 'do=resendpwd&pwauth=secret123&sectok=csrf456&id=start');

        $this->requestPage('wiki:syntax', "show\nforged");

        $fields = $this->decodeOnlyLine();
        $this->assertSame('showforged', $fields['act']);
        $this->assertStringNotContainsString('secret123', $fields['query']);
        $this->assertStringNotContainsString('csrf456', $fields['query']);
        $this->assertStringContainsString('pwauth=[REDACTED]', $fields['query']);
        $this->assertStringContainsString('sectok=[REDACTED]', $fields['query']);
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
