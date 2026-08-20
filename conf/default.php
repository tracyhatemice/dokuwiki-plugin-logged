<?php

/**
 * Default values of settings.
 *
 * @license GPL 2 http://www.gnu.org/licenses/gpl-2.0.html
 * @author Jens Brokfeld <geofreak.de@gmail.com>
 */

$conf['enabled'] = 1;
$conf['log_types'] = 'page,media';
$conf['skip_admin'] = 0;
$conf['ip'] = 1;
$conf['user'] = 1;
// off by default: this is a blocking reverse DNS lookup on every request
$conf['host_name'] = 0;
$conf['query_string'] = 1;
$conf['user_agent'] = 1;
$conf['ns_exclude'] = '';
