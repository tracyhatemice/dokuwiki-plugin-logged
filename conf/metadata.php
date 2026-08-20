<?php

/**
 * Meta informations of settings.
 * https://www.dokuwiki.org/devel:configuration#configuration_metadata
 * @license GPL 2 http://www.gnu.org/licenses/gpl-2.0.html
 * @author Jens Brokfeld <geofreak.de@gmail.com>
 */

$meta['enabled'] = array('onoff');
$meta['log_types'] = array('multicheckbox', '_choices' => array('page', 'media'), '_other' => 'never');
$meta['skip_admin'] = array('onoff');
$meta['ip'] = array('onoff');
$meta['user'] = array('onoff');
$meta['host_name'] = array('onoff');
$meta['query_string'] = array('onoff');
$meta['user_agent'] = array('onoff');
$meta['ns_exclude'] = array('regex');
