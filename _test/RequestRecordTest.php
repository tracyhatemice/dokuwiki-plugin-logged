<?php

namespace dokuwiki\plugin\logged\test;

use dokuwiki\plugin\logged\RequestRecord;
use DokuWikiTest;

/**
 * Tests for the record built for each logged request.
 *
 * @group plugin_logged
 * @group plugins
 */
class RequestRecordTest extends DokuWikiTest
{
    protected array $context = [
        'type' => 'page',
        'admin' => false,
        'id' => 'wiki:syntax',
        'act' => 'show',
        'ip' => '192.0.2.10',
        'user' => 'bob',
        'host' => 'client.example.org',
        'query' => 'id=wiki:syntax&do=show',
        'ua' => 'Mozilla/5.0',
    ];

    protected array $options = [
        'log_types' => 'page,media',
        'skip_admin' => 0,
        'ip' => 1,
        'user' => 1,
        'host_name' => 1,
        'query_string' => 1,
        'user_agent' => 1,
        'ns_exclude' => '',
    ];

    protected function record(array $context = [], array $options = []): RequestRecord
    {
        return new RequestRecord($context + $this->context, $options + $this->options);
    }

    protected function decode(RequestRecord $record): array
    {
        $json = $record->details();
        $this->assertNotNull($json);

        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    public function testLogsEveryEnabledField()
    {
        $this->assertSame(
            [
                'id' => 'wiki:syntax',
                'act' => 'show',
                'ip' => '192.0.2.10',
                'user' => 'bob',
                'host' => 'client.example.org',
                'query' => 'id=wiki:syntax&do=show',
                'ua' => 'Mozilla/5.0',
            ],
            $this->decode($this->record())
        );
    }

    public function testIdAndActionAreAlwaysLogged()
    {
        $fields = $this->decode($this->record([], [
            'ip' => 0,
            'user' => 0,
            'host_name' => 0,
            'query_string' => 0,
            'user_agent' => 0,
        ]));

        $this->assertSame(['id' => 'wiki:syntax', 'act' => 'show'], $fields);
    }

    /**
     * @dataProvider provideOptionalFields
     */
    public function testDisabledFieldIsOmitted($setting, $key)
    {
        $this->assertArrayHasKey($key, $this->decode($this->record()));
        $this->assertArrayNotHasKey($key, $this->decode($this->record([], [$setting => 0])));
    }

    public static function provideOptionalFields()
    {
        return [
            'ip' => ['ip', 'ip'],
            'user' => ['user', 'user'],
            'host name' => ['host_name', 'host'],
            'query string' => ['query_string', 'query'],
            'user agent' => ['user_agent', 'ua'],
        ];
    }

    public function testEnabledFieldIsLoggedEmptyWhenAbsent()
    {
        $fields = $this->decode($this->record(['user' => '']));

        $this->assertArrayHasKey('user', $fields);
        $this->assertSame('', $fields['user']);
    }

    /**
     * Settings that have been through the config manager arrive as strings.
     */
    public function testStringConfigValuesAreHonoured()
    {
        $this->assertArrayHasKey('user', $this->decode($this->record([], ['user' => '1'])));
        $this->assertArrayNotHasKey('user', $this->decode($this->record([], ['user' => '0'])));
    }

    /**
     * @dataProvider provideMessages
     */
    public function testMessageSaysWhoDidWhat($context, $options, $expected)
    {
        $this->assertSame($expected, $this->record($context, $options)->message());
    }

    public static function provideMessages()
    {
        return [
            'a page view' => [
                ['user' => 'bob', 'act' => 'show', 'id' => 'wiki:syntax'], [],
                'bob show wiki:syntax',
            ],
            'an edit' => [
                ['user' => 'bob', 'act' => 'edit', 'id' => 'wiki:syntax'], [],
                'bob edit wiki:syntax',
            ],
            'a media fetch' => [
                ['user' => 'bob', 'act' => 'media', 'id' => 'wiki:logo.png'], [],
                'bob media wiki:logo.png',
            ],
            'nobody logged in' => [
                ['user' => '', 'act' => 'show', 'id' => 'start'], [],
                'anonymous show start',
            ],
            'an action with no page' => [
                ['user' => 'bob', 'act' => 'login', 'id' => ''], [],
                'bob login',
            ],
            'nobody, and no page' => [
                ['user' => '', 'act' => 'login', 'id' => ''], [],
                'anonymous login',
            ],
            'nothing at all' => [
                ['user' => '', 'act' => '', 'id' => ''], [],
                'anonymous',
            ],
        ];
    }

    /**
     * Switching the user field off has to keep names out of the message too,
     * or the setting just moves them from one line to the other.
     */
    public function testMessageOmitsTheUserWhenTheFieldIsOff()
    {
        $record = $this->record(['user' => 'bob'], ['user' => 0]);

        $this->assertSame('show wiki:syntax', $record->message());
        $this->assertStringNotContainsString('bob', $record->message());
        $this->assertStringNotContainsString('anonymous', $record->message());
    }

    /**
     * One entry per request means the details must not be pretty printed, or
     * every request would cost eight lines instead of one.
     */
    public function testDetailsAreASingleCompactLine()
    {
        $json = $this->record()->details();

        $this->assertStringNotContainsString("\n", $json);
        $this->assertStringNotContainsString('    ', $json);
    }

    /**
     * @dataProvider provideExclusions
     */
    public function testExclusionPattern($nsExclude, $id, $excluded)
    {
        $record = $this->record(['id' => $id], ['ns_exclude' => $nsExclude]);

        $this->assertSame($excluded, $record->isExcluded());
    }

    public static function provideExclusions()
    {
        return [
            'no pattern logs everything' => ['', 'wiki:syntax', false],
            'a namespace' => ['wiki', 'wiki:syntax', true],
            'a deeper page in it' => ['wiki', 'wiki:deep:page', true],
            'the start page itself' => ['wiki', 'wiki', true],
            'an unrelated namespace' => ['wiki', 'playground:test', false],
            'anchored to the root' => ['^wiki:', 'wiki:syntax', true],
            'anchored, so not below another ns' => ['^wiki:', 'en:wiki:syntax', false],
            'alternation' => ['playground|sandbox', 'sandbox:test', true],
            'alternation matching neither' => ['playground|sandbox', 'wiki:syntax', false],
            'an exact page id' => ['^wiki:syntax$', 'wiki:syntax', true],
            'a sibling of that page' => ['^wiki:syntax$', 'wiki:syntax:sub', false],
            'a character class' => ['^[a-z]{2}:playground$', 'de:playground', true],
            'case insensitive by default' => ['playground', 'PlayGround:test', true],
            // an unanchored pattern is a substring match, which is the point:
            // it is what makes a bare namespace name cover every language prefix
            'unanchored also matches a prefix' => ['wiki', 'wikipedia:test', true],
        ];
    }

    /**
     * The case this pattern matching exists for: the translation plugin puts
     * every language in its own root namespace, so one exclusion has to cover
     * en:playground, jp:playground and any language added later.
     */
    public function testExclusionAcrossTranslationLanguages()
    {
        $pattern = '^[a-z]{2}:playground(:|$)';

        foreach (['en:playground', 'jp:playground', 'de:playground:sub'] as $id) {
            $record = $this->record(['id' => $id], ['ns_exclude' => $pattern]);
            $this->assertTrue($record->isExcluded(), "$id should have been excluded");
        }

        foreach (['en:wiki:syntax', 'playground', 'en:playgrounds'] as $id) {
            $record = $this->record(['id' => $id], ['ns_exclude' => $pattern]);
            $this->assertFalse($record->isExcluded(), "$id should have been logged");
        }
    }

    /**
     * The config manager rejects a pattern that does not compile, so this is
     * only reachable via a hand-edited local.php. Keep logging rather than
     * silently dropping every request.
     */
    public function testUncompilablePatternDoesNotStopLogging()
    {
        $record = $this->record([], ['ns_exclude' => '(unclosed']);

        $this->assertFalse($record->isExcluded());
    }

    public function testTypeAndAdminAreNotLoggedAsFields()
    {
        $fields = $this->decode($this->record());

        $this->assertArrayNotHasKey('type', $fields);
        $this->assertArrayNotHasKey('admin', $fields);
    }

    public function testPatternIsMatchedAgainstTheIdOnly()
    {
        $record = $this->record(
            ['id' => 'wiki:syntax', 'ua' => 'playground', 'query' => 'playground'],
            ['ns_exclude' => 'playground']
        );

        $this->assertFalse($record->isExcluded());
    }

    /**
     * @dataProvider provideTypes
     */
    public function testRequestTypeCanBeSwitchedOff($logTypes, $type, $excluded)
    {
        $record = $this->record(['type' => $type], ['log_types' => $logTypes]);

        $this->assertSame($excluded, $record->isExcluded());
    }

    public static function provideTypes()
    {
        return [
            'both, a page' => ['page,media', 'page', false],
            'both, a media fetch' => ['page,media', 'media', false],
            'pages only, a page' => ['page', 'page', false],
            'pages only, a media fetch' => ['page', 'media', true],
            'media only, a page' => ['media', 'page', true],
            'media only, a media fetch' => ['media', 'media', false],
            'neither logs nothing' => ['', 'page', true],
            'order does not matter' => ['media,page', 'page', false],
            'surrounding whitespace' => ['page , media', 'media', false],
            'an unknown type is not logged' => ['page,media', 'comment', true],
        ];
    }

    /**
     * A gap in the config must not silently switch the whole log off.
     */
    public function testMissingTypeSettingLogsBoth()
    {
        foreach (['page', 'media'] as $type) {
            $options = $this->options;
            unset($options['log_types']);

            $record = new RequestRecord(['type' => $type] + $this->context, $options);
            $this->assertFalse($record->isExcluded(), "$type should have been logged");
        }
    }

    /**
     * @dataProvider provideAdmins
     */
    public function testAdminRequestsCanBeSkipped($skipAdmin, $isAdmin, $excluded)
    {
        $record = $this->record(['admin' => $isAdmin], ['skip_admin' => $skipAdmin]);

        $this->assertSame($excluded, $record->isExcluded());
    }

    public static function provideAdmins()
    {
        return [
            'off, an admin' => [0, true, false],
            'off, an ordinary user' => [0, false, false],
            'on, an admin' => [1, true, true],
            'on, an ordinary user' => [1, false, false],
            'on as a string, an admin' => ['1', true, true],
            'on, admin flag absent' => [1, null, false],
        ];
    }

    public function testAdminSkipAppliesToMediaToo()
    {
        $record = $this->record(
            ['type' => 'media', 'admin' => true],
            ['skip_admin' => 1]
        );

        $this->assertTrue($record->isExcluded());
    }

    /**
     * A record must never break the one-line-per-request structure of the log,
     * whatever the client sends.
     */
    public function testHostileValuesStayOnOneLine()
    {
        $json = $this->record([
            'ua' => "evil\"\t\r\nMozilla\\",
            'query' => "id=x\nfake",
        ])->details();

        $this->assertStringNotContainsString("\n", $json);
        $this->assertStringNotContainsString("\r", $json);
        $this->assertStringNotContainsString("\t", $json);

        $fields = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame("evil\"\t\r\nMozilla\\", $fields['ua']);
        $this->assertSame("id=x\nfake", $fields['query']);
    }

    public function testInvalidUtf8DoesNotLoseTheRecord()
    {
        $json = $this->record(['ua' => "bad\xB1\x31utf8"])->details();

        $this->assertNotNull($json);
        $fields = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('ua', $fields);
    }

    public function testMissingContextDoesNotWarn()
    {
        $record = new RequestRecord([], $this->options);

        $this->assertSame(
            ['id' => '', 'act' => '', 'ip' => '', 'user' => '', 'host' => '', 'query' => '', 'ua' => ''],
            $this->decode($record)
        );
        $this->assertSame('anonymous', $record->message());
        $this->assertTrue($record->isExcluded(), 'a request of no known type is not logged');
    }

    public function testMissingOptionsDoNotWarn()
    {
        $record = new RequestRecord($this->context, []);

        $this->assertSame(['id' => 'wiki:syntax', 'act' => 'show'], $this->decode($record));
        $this->assertFalse($record->isExcluded());
    }

    public function testSensitiveQueryParametersAreRedacted()
    {
        $query = 'do=resendpwd&pwauth=resetSecret&sectok=csrf123&tok=media456'
            . '&P=pwd1&pass[]=pwd2&oldpass=old1&newpass=new2&password=pw3&u=alice&id=wiki:syntax';
        $fields = $this->decode($this->record(['query' => $query], ['user' => 1]));

        $this->assertSame(
            'do=resendpwd&pwauth=[REDACTED]&sectok=[REDACTED]&tok=[REDACTED]'
            . '&P=[REDACTED]&pass[]=[REDACTED]&oldpass=[REDACTED]&newpass=[REDACTED]'
            . '&password=[REDACTED]&u=alice&id=wiki:syntax',
            $fields['query']
        );

        // With user=0, u= must also be redacted
        $anonFields = $this->decode(
            $this->record(['query' => '?u=alice&token=xyz&code=oauth&sig=s1&do=login'], ['user' => 0])
        );
        $this->assertSame(
            '?u=[REDACTED]&token=[REDACTED]&code=[REDACTED]&sig=[REDACTED]&do=login',
            $anonFields['query']
        );

        // PHP query parser edge cases: leading +/space, percent-encoded keys, newline in brackets, nested keys
        $bypassQuery = '+pwauth=s1&%20sectok=s2&%70%77%61%75%74%68=s3'
            . '&pass%5B%0A%5D=s4&user[pass]=s5&a[token]=s6&arr[p]=keep';
        $bypassFields = $this->decode($this->record(['query' => $bypassQuery], ['user' => 1]));
        $this->assertSame(
            '+pwauth=[REDACTED]&%20sectok=[REDACTED]&%70%77%61%75%74%68=[REDACTED]'
            . '&pass%5B%0A%5D=[REDACTED]&user[pass]=[REDACTED]&a[token]=[REDACTED]&arr[p]=keep',
            $bypassFields['query']
        );
    }

    public function testNsExcludeDoesNotSuppressWikiWideActionsOrExternalMedia()
    {
        $wikiWide = [
            'admin',
            'login',
            'logout',
            'register',
            'resendpwd',
            'profile',
            'profile_delete',
            'search',
            'media',
            'recent',
            'index',
        ];
        foreach ($wikiWide as $act) {
            $record = $this->record(
                ['type' => 'page', 'act' => $act, 'id' => 'playground'],
                ['ns_exclude' => 'playground']
            );
            $this->assertFalse($record->isExcluded(), "Wiki-wide action '$act' must not be excluded by ns_exclude");
        }

        $extMedia = $this->record(
            ['type' => 'media', 'act' => 'media', 'id' => 'https://example.com/playground.png'],
            ['ns_exclude' => 'playground']
        );
        $this->assertFalse($extMedia->isExcluded(), 'External media URL must not be excluded by ns_exclude');

        // Page-scoped actions and local media still honor ns_exclude
        foreach (['show', 'edit', 'export_raw', 'diff', 'revisions'] as $act) {
            $record = $this->record(
                ['type' => 'page', 'act' => $act, 'id' => 'playground:test'],
                ['ns_exclude' => 'playground']
            );
            $this->assertTrue($record->isExcluded(), "Page-scoped action '$act' should still be excluded");
        }
        $localMedia = $this->record(
            ['type' => 'media', 'act' => 'media', 'id' => 'playground:img.png'],
            ['ns_exclude' => 'playground']
        );
        $this->assertTrue($localMedia->isExcluded());
    }

    public function testMessageSanitizesControlCharsFieldsAreCappedAndMediaStatusIncluded()
    {
        $msgRecord = $this->record([
            'user' => "bob\tforged",
            'act' => "show\r\nforged",
            'id' => "wiki:syntax\nnext",
        ]);
        $msg = $msgRecord->message();
        $this->assertStringNotContainsString("\n", $msg);
        $this->assertStringNotContainsString("\r", $msg);
        $this->assertStringNotContainsString("\t", $msg);

        $longUtf8 = str_repeat('中', 500); // 1500 bytes
        $longAct = str_repeat('a', 500);
        $capRecord = $this->record([
            'type' => 'media',
            'act' => $longAct,
            'id' => $longUtf8,
            'query' => 'q=' . $longUtf8,
            'ua' => $longUtf8,
            'status' => 403,
        ]);
        $capFields = $this->decode($capRecord);
        $this->assertLessThanOrEqual(128, strlen($capFields['act']));
        $this->assertLessThanOrEqual(512, strlen($capFields['id']));
        $this->assertLessThanOrEqual(1024, strlen($capFields['query']));
        $this->assertLessThanOrEqual(512, strlen($capFields['ua']));
        $this->assertTrue(mb_check_encoding($capFields['id'], 'UTF-8'));
        $this->assertTrue(mb_check_encoding($capFields['query'], 'UTF-8'));
        $this->assertTrue(mb_check_encoding($capFields['ua'], 'UTF-8'));
        $this->assertSame(403, $capFields['status']);
        $this->assertLessThanOrEqual(128 + 512 + 32, strlen($capRecord->message()));
    }
}
