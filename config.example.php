<?php
return [
    'app_name'=>'JCI Enterprise JDP Platform','app_key'=>'REPLACE_WITH_RANDOM_SECRET_AT_LEAST_32_CHARACTERS','debug'=>false,'base_url'=>'',
    'db'=>['host'=>'127.0.0.1','port'=>3306,'name'=>'jci_jdp','user'=>'jci_app','password'=>'change-this','charset'=>'utf8mb4'],
    'procurement_report_enabled'=>false,
    'procurement_report_time'=>'09:00', // Local time in Asia/Kolkata.
    'procurement_report_recipients'=>[],
    'procurement_supplier_url'=>'', // Supplier-facing JDP URL, defaults to base_url.
    'workflow_smtp_enabled'=>false,
    'recovery_smtp_enabled'=>true, // Set false in a demo environment without SMTP.
    'audit_backup'=>['enabled'=>false,'directory'=>'','public_key_file'=>''],
    'siem_syslog'=>['enabled'=>false,'host'=>'','port'=>6514,'source'=>'','ca_file'=>''],
    'workflow_sms'=>['enabled'=>false,'account_sid'=>'','api_key_sid'=>'','api_key_secret'=>'','messaging_service_sid'=>''],
    'power_bi_key'=>'', // Optional dedicated key, at least 32 random characters.
    'smtp'=>['host'=>'smtp.gmail.com','port'=>587,'username'=>'','password'=>'','from_email'=>'','from_name'=>'JCI JDP'],
    'setu'=>[
        'base_url'=>'https://dg-sandbox.setu.co',
        'client_id'=>'',
        'client_secret'=>'',
        'product_instance_id'=>'',
    ],
];
