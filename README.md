# Logged Plugin for DokuWiki

Logs every page and media request through DokuWiki's own logging facility, so
the records rotate daily, honour `$conf['dontlog']`, and show up in the
**Log Viewer** admin panel alongside the error and deprecation logs.

## What it writes

One file per day at `$conf['logdir']/logged/YYYY-MM-DD.log` — by default
`data/log/logged/`. Each request costs two lines: a summary, then its full
record as an indented detail line, which is the shape DokuWiki's Log Viewer
renders as an entry with its details folded underneath.

```
2026-08-20 14:03:11		bob edit wiki:syntax
  {"id":"wiki:syntax","act":"edit","ip":"192.0.2.10","user":"bob","query":"id=wiki:syntax&do=edit","ua":"Mozilla/5.0 …"}
2026-08-20 14:03:19		anonymous media wiki:logo.png
  {"id":"wiki:logo.png","act":"media","ip":"198.51.100.7","user":"","query":"","ua":"Mozilla/5.0 …"}
```

The summary line is the facility's own three tab-separated columns: the
timestamp, an empty source column — a file and line number mean nothing for a
request — and the message, which reads as who did what to which page. Visitors
who are not logged in appear as `anonymous`.

Switching the `user` setting off drops the name from the message as well as the
details, leaving just the action and the page, so the setting really does keep
names out of the log rather than moving them from one line to the other.

The detail line is indented by two spaces and holds the whole record as one
compact JSON object:

| Key     | Meaning                                                                |
| ------- | ---------------------------------------------------------------------- |
| `id`    | Page id, or media id for a media request                               |
| `act`   | Action (`show`, `edit`, `save`, …), or `media` for a media request     |
| `ip`    | Client IP, as resolved by DokuWiki                                     |
| `user`  | Logged in user, empty for anonymous visitors                           |
| `host`  | Reverse DNS name of the client                                         |
| `query` | Raw query string                                                       |
| `ua`    | User agent                                                             |

`id` and `act` are always written. The others appear only while their setting is
on, so the shape of the object follows your configuration.

The JSON is compact rather than pretty printed on purpose: with an entry per
request, pretty printing would cost nine lines where two will do, and would
break each record across lines that no longer parse on their own.

Because the payload is JSON, anything a client sends is escaped: a user agent or
query string containing quotes, tabs or newlines can neither break the two lines
per request structure nor forge an extra entry.

### Reading the log

The Log Viewer admin panel gives you a date picker and a table. From the shell,
the indented lines are a stream of JSON objects, so stripping the indent hands
the whole log to `jq`:

```sh
# every detail line, as JSON
details() { grep -h '^  ' "$@" | cut -c3-; }

# hits per user, busiest first
details data/log/logged/*.log | jq -r .user | sort | uniq -c | sort -rn

# every edit made today
details data/log/logged/$(date +%F).log | jq 'select(.act == "edit")'

# unique visitors per day
for f in data/log/logged/*.log; do
    echo "$(basename "$f" .log) $(details "$f" | jq -r .ip | sort -u | wc -l)"
done
```

To skim without `jq`, the summary lines alone read as a plain activity list:

```sh
# what happened today, in order
grep -v '^  ' data/log/logged/$(date +%F).log | cut -f1,3

# busiest pages, ignoring anonymous traffic
grep -hv '^  ' data/log/logged/*.log | cut -f3 | grep -v '^anonymous ' |
    awk '{print $3}' | sort | uniq -c | sort -rn
```

## Configuration

| Setting        | Default | Effect                                                                                       |
| -------------- | ------- | -------------------------------------------------------------------------------------------- |
| `enabled`      | on      | Master switch                                                                                 |
| `log_types`    | both    | Which kinds of request to log: wiki pages, media files, or both. Clearing both stops logging  |
| `skip_admin`   | off     | Leave out requests made while logged in as a superuser                                        |
| `ip`           | on      | Include `ip`                                                                                  |
| `user`         | on      | Include `user`                                                                                |
| `host_name`    | **off** | Include `host`. This is a reverse DNS lookup on every request and blocks the response until it finishes or times out — switch it on only if your resolver is fast and local |
| `query_string` | on      | Include `query`                                                                               |
| `user_agent`   | on      | Include `ua`                                                                                  |
| `ns_exclude`   | empty   | Regular expression; requests whose page id matches are not logged. Empty logs everything. See below |

To turn the log off entirely without disabling the plugin, add `logged` to
DokuWiki's own `dontlog` setting.

`skip_admin` covers superusers only — the accounts listed in DokuWiki's
`superuser` setting — not managers. It is off by default, and worth leaving off
if you treat this as an audit trail rather than traffic statistics: a log that
exempts the most privileged accounts cannot answer "who deleted that page".

### Excluding pages

`ns_exclude` is one regular expression, matched against the page id (the media
id for media requests) and nothing else. It is applied unanchored and case
insensitively, as `/your pattern/ui` — the same delimiter and flags the config
manager validates your input with, so a pattern the settings page accepts is
exactly the pattern that runs. Write it without delimiters.

Unanchored means a bare name is a substring match, which is what makes one
pattern cover a translated wiki. With the translation plugin putting each
language in its own root namespace:

| Pattern                   | Excludes                                                            |
| ------------------------- | ------------------------------------------------------------------- |
| `playground`              | `playground`, `en:playground`, `jp:playground` — and `playgrounds`   |
| `^[a-z]{2}:playground(:\|$)` | `en:playground` and everything below it, in any two-letter language |
| `^(en\|jp):internal:`      | `internal:` only under those two languages                          |
| `^wiki:`                  | the `wiki` namespace at the root, but not `en:wiki:`                 |
| `internal\|private`        | either word, anywhere in the id                                     |

Anchor with `^` and `$` when a substring match is too broad. Because the id ends
at the page name, `(:|$)` after a namespace is the idiom for "this namespace and
everything below it, but not `playgrounds`".

If a pattern that does not compile reaches the plugin — only possible by editing
`conf/local.php` by hand, since the settings page rejects them — logging
continues rather than stopping. For an audit log, recording too much is the safer
failure.

## Requirements

Current DokuWiki releases, on PHP 8.2 or newer. Tested against PHP 8.2 and 8.5.

## Installation

Install into `lib/plugins/logged/`. If the directory has any other name the
plugin will not load.

Or install from URL:
```
https://github.com/tracyhatemice/dokuwiki-plugin-logged/zipball/master
```

Please refer to https://www.dokuwiki.org/plugins for additional info on how to
install plugins in DokuWiki.

## Upgrading from the 2021 release

The log moved, so nothing is written to `data/media/admin/logs/*.csv` any more.
Existing CSVs are left untouched; archive or delete them yourself.

Beyond the new location and format:

- The `date`, `time` and `monthly` settings are gone. The facility always stamps
  each line with the full timestamp and always rotates daily.
- `host_name` now defaults to off, because of the blocking DNS lookup.
- `ns_exclude` is now a **regular expression** matched against the resolved page
  id, replacing the semicolon separated list of namespace prefixes. Rewrite a
  list as an alternation: `playground;wiki:internal` becomes
  `playground|wiki:internal`. A single-entry setting needs no change.
- That id is also what fixes a long standing bug: the old check compared against
  `id=…` at the start of the query string, which is empty on rewritten URLs, so
  exclusions silently did nothing on any wiki with `userewrite` enabled. Check
  your pattern still says what you want, because it is about to start taking
  effect.

## Development

The tests run inside a DokuWiki checkout, which supplies the test harness:

```sh
ln -s "$PWD" /path/to/dokuwiki/lib/plugins/logged
cd /path/to/dokuwiki/_test && composer install
vendor/bin/phpunit ../lib/plugins/logged/_test/
```

## License

Copyright © 2026 tracyhatemice  <tracyhatemice@users.noreply.github.com>
Copyright © 2015-2021 Jens Brokfeld <geofreak.de@gmail.com>

This program is free software; you can redistribute it and/or modify
it under the terms of the GNU General Public License as published by
the Free Software Foundation; version 2 of the License

This program is distributed in the hope that it will be useful,
but WITHOUT ANY WARRANTY; without even the implied warranty of
MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
[GNU General Public License](LICENSE) for more details.
