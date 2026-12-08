<?php
/** Version 1.0.0 initial schema. Applied idempotently by sevenbytetosla_install_schema(). */
if (!defined('WHMCS')) { die('This file cannot be accessed directly'); }
return array(
    'tables' => array(
        'mod_sevenbytetosla_attempts',
        'mod_sevenbytetosla_transactions',
        'mod_sevenbytetosla_reversals',
        'mod_sevenbytetosla_settings',
        'mod_sevenbytetosla_migrations',
    ),
);
