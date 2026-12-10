<?php

//print_r($_SERVER);die();

$sitepad['db_name'] = 'gladmad1h4b2_317';
$sitepad['db_user'] = 'gladmad1h4b2_317';
$sitepad['db_pass'] = '-dD7vo@Hc-';
$sitepad['db_host'] = 'localhost';
$sitepad['db_table_prefix'] = 'Si5BjQB_';
$sitepad['charset'] = 'utf8mb4';
$sitepad['collate'] = 'utf8mb4_unicode_ci';
$sitepad['serving_url'] = 'cpt.gladmansolutions.co.za';// URL without protocol but with directory as well
$sitepad['url'] = 'https://cpt.gladmansolutions.co.za';
$sitepad['relativeurl'] = '';
$sitepad['.sitepad'] = '/home/gladmad1h4b2';
$sitepad['sitepad_plugin_path'] = '/usr/local/sitepad';
$sitepad['editor_path'] = '/usr/local/sitepad/editor';
$sitepad['path'] = dirname(__FILE__);
$sitepad['AUTH_KEY'] = 'ARIhhPPRZ8z2sPOePbsWE2yPxIlDMhWrsMd7sNxIMeFOkgf6ODDhp4e1nHULRwdU';
$sitepad['SECURE_AUTH_KEY'] = 'NsVGmdpAL7ptGUwcegfneQr9rS1MZOsXYA0fH7gpvEsQn2OQ8b5PpT7NeRcEELQ6';
$sitepad['LOGGED_IN_KEY'] = 'ykQtFf9KrCCUirX3ULNj1RhteTEIqIUNsxGmfUT7GdyTeBhes7lkb7IL318R6DLy';
$sitepad['NONCE_KEY'] = 'lMUbSoJl2SMzyAsehM5vYdzPU3tGQXbENfQ0DrZZbe0zWDo8qtVFpVz52rnSmNuy';
$sitepad['AUTH_SALT'] = 'Roj1fwNiy5jNE77OgWccdir4NSBFPgTCjhwENlx9pBQZvgjwBFcfa9CiOjI086y6';
$sitepad['SECURE_AUTH_SALT'] = '8IDiyzmfX54aLcDuwW1oCZ16aRtXryz9Z0myDnMRNv64xCW7iSwlLnRXr7aAu8EP';
$sitepad['LOGGED_IN_SALT'] = 'BRfwUTOo3VoAsO0wNOxcQP0eFHSSHrsikSBqPDXvruwnUsBa73umNJMeWam4W5B0';
$sitepad['NONCE_SALT'] = 'j5fIhqMKMNvWsdQ91lKkSyLh2LPUf9KRJiL5m2KoyWy7nwuSHR99npE2jOkMEOrz';

$gladmanSwap = __DIR__ . '/gladman-swap-images.php';
if (is_file($gladmanSwap)) {
	include $gladmanSwap;
}

if(!include_once($sitepad['editor_path'].'/site-inc/bootstrap.php')){
	die('Could not include the bootstrap.php. One of the reasons could be open_basedir restriction !');
}

