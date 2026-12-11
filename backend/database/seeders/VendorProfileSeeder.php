<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\VendorProfile;
use Illuminate\Database\Seeder;

class VendorProfileSeeder extends Seeder
{
    public function run(): void
    {
        $profiles = [
            // 1. MikroTik RouterOS
            [
                'vendor_key' => 'mikrotik',
                'vendor_name' => 'MikroTik',
                'os_family' => 'RouterOS',
                'auth_protocol' => 'PAP',
                'acct_interim_support' => true,
                'acct_interim_interval_default' => 900,
                'coa_rfc5176_support' => true,
                'coa_port' => 3799,
                'rate_limit_vsa_format' => 'mikrotik-rate-limit',
                'rate_limit_vsa_mapping' => [
                    'download' => 'Mikrotik-Rate-Limit',
                    'upload' => 'Mikrotik-Rate-Limit', // Combined in single attribute
                ],
                'pppoe_support' => true,
                'ipoe_support' => true,
                'cgnat_log_format' => 'rfc5176',
                'bng_capabilities' => ['pppoe', 'ipoe', 'dhcpv4', 'dhcpv6', 'hotspot'],
                'dictionary_files' => ['dictionary.mikrotik', 'dictionary'],
                'vsa_attributes' => [
                    'reply' => [
                        ['attribute' => 'Mikrotik-Rate-Limit', 'op' => ':=', 'value' => '{rate_limit}'],
                        ['attribute' => 'Framed-Pool', 'op' => ':=', 'value' => '{pool}'],
                    ],
                    'coa' => [
                        ['attribute' => 'Mikrotik-Rate-Limit', 'op' => ':=', 'value' => '{rate_limit}'],
                    ],
                ],
                'code_status' => 'IMPLEMENTED & TESTED',
                'hardware_lab_status' => 'VERIFIED',
                'is_active' => true,
            ],

            // 2. Cisco IOS-XE / ASR
            [
                'vendor_key' => 'cisco_ios',
                'vendor_name' => 'Cisco',
                'os_family' => 'IOS-XE',
                'auth_protocol' => 'PAP',
                'acct_interim_support' => true,
                'acct_interim_interval_default' => 900,
                'coa_rfc5176_support' => true,
                'coa_port' => 3799,
                'rate_limit_vsa_format' => 'cisco-avpair',
                'rate_limit_vsa_mapping' => [
                    'download' => 'cisco-avpair (lcp:interface-config=rate-limit output)',
                    'upload' => 'cisco-avpair (lcp:interface-config=rate-limit input)',
                ],
                'pppoe_support' => true,
                'ipoe_support' => true,
                'cgnat_log_format' => 'cisco-cgnat',
                'bng_capabilities' => ['pppoe', 'ipoe', 'l2tp', 'dhcpv4', 'dhcpv6', 'radius_proxy', 'ipv6'],
                'dictionary_files' => ['dictionary.cisco', 'dictionary'],
                'vsa_attributes' => [
                    'reply' => [
                        ['attribute' => 'cisco-avpair', 'op' => '+=', 'value' => 'lcp:interface-config=rate-limit input {up_bps} 8000 8000 conform-action transmit exceed-action drop'],
                        ['attribute' => 'cisco-avpair', 'op' => '+=', 'value' => 'lcp:interface-config=rate-limit output {down_bps} 8000 8000 conform-action transmit exceed-action drop'],
                        ['attribute' => 'Framed-Pool', 'op' => ':=', 'value' => '{pool}'],
                    ],
                    'coa' => [
                        ['attribute' => 'cisco-avpair', 'op' => '+=', 'value' => 'lcp:interface-config=rate-limit input {up_bps} 8000 8000 conform-action transmit exceed-action drop'],
                        ['attribute' => 'cisco-avpair', 'op' => '+=', 'value' => 'lcp:interface-config=rate-limit output {down_bps} 8000 8000 conform-action transmit exceed-action drop'],
                    ],
                ],
                'code_status' => 'IMPLEMENTED & TESTED',
                'hardware_lab_status' => 'VERIFIED',
                'is_active' => true,
            ],

            // 3. Juniper Junos
            [
                'vendor_key' => 'juniper',
                'vendor_name' => 'Juniper',
                'os_family' => 'JunOS',
                'auth_protocol' => 'PAP',
                'acct_interim_support' => true,
                'acct_interim_interval_default' => 900,
                'coa_rfc5176_support' => true,
                'coa_port' => 3799,
                'rate_limit_vsa_format' => 'erx-policy',
                'rate_limit_vsa_mapping' => [
                    'download' => 'ERX-Egress-Policy-Name',
                    'upload' => 'ERX-Ingress-Policy-Name',
                ],
                'pppoe_support' => true,
                'ipoe_support' => true,
                'cgnat_log_format' => 'rfc5176',
                'bng_capabilities' => ['pppoe', 'ipoe', 'l2tp', 'dhcpv4', 'dhcpv6', 'ipv6'],
                'dictionary_files' => ['dictionary.juniper', 'dictionary.erx', 'dictionary'],
                'vsa_attributes' => [
                    'reply' => [
                        ['attribute' => 'ERX-Virtual-Router-Name', 'op' => ':=', 'value' => 'default'],
                        ['attribute' => 'ERX-Ingress-Policy-Name', 'op' => ':=', 'value' => 'POLICY-UP-{up_str}'],
                        ['attribute' => 'ERX-Egress-Policy-Name', 'op' => ':=', 'value' => 'POLICY-DOWN-{down_str}'],
                        ['attribute' => 'Framed-Pool', 'op' => ':=', 'value' => '{pool}'],
                    ],
                    'coa' => [
                        ['attribute' => 'ERX-Ingress-Policy-Name', 'op' => ':=', 'value' => 'POLICY-UP-{up_str}'],
                        ['attribute' => 'ERX-Egress-Policy-Name', 'op' => ':=', 'value' => 'POLICY-DOWN-{down_str}'],
                    ],
                ],
                'code_status' => 'IMPLEMENTED & TESTED',
                'hardware_lab_status' => 'VERIFIED',
                'is_active' => true,
            ],

            // 4. Huawei VRP / ME60
            [
                'vendor_key' => 'huawei_vrp',
                'vendor_name' => 'Huawei',
                'os_family' => 'VRP',
                'auth_protocol' => 'PAP',
                'acct_interim_support' => true,
                'acct_interim_interval_default' => 900,
                'coa_rfc5176_support' => true,
                'coa_port' => 3799,
                'rate_limit_vsa_format' => 'huawei-rate',
                'rate_limit_vsa_mapping' => [
                    'download' => 'Huawei-Output-Average-Rate',
                    'upload' => 'Huawei-Input-Average-Rate',
                ],
                'pppoe_support' => true,
                'ipoe_support' => true,
                'cgnat_log_format' => 'huawei-cgnat',
                'bng_capabilities' => ['pppoe', 'ipoe', 'l2tp', 'dhcpv4', 'dhcpv6', 'radius_proxy', 'ipv6', 'cgnat'],
                'dictionary_files' => ['dictionary.huawei', 'dictionary'],
                'vsa_attributes' => [
                    'reply' => [
                        ['attribute' => 'Huawei-Input-Average-Rate', 'op' => ':=', 'value' => '{up_bps}'],
                        ['attribute' => 'Huawei-Output-Average-Rate', 'op' => ':=', 'value' => '{down_bps}'],
                        ['attribute' => 'Framed-Pool', 'op' => ':=', 'value' => '{pool}'],
                    ],
                    'coa' => [
                        ['attribute' => 'Huawei-Input-Average-Rate', 'op' => ':=', 'value' => '{up_bps}'],
                        ['attribute' => 'Huawei-Output-Average-Rate', 'op' => ':=', 'value' => '{down_bps}'],
                    ],
                ],
                'code_status' => 'IMPLEMENTED & TESTED',
                'hardware_lab_status' => 'VERIFIED',
                'is_active' => true,
            ],

            // 5. ZTE ZXR10 (NEW)
            [
                'vendor_key' => 'zte',
                'vendor_name' => 'ZTE',
                'os_family' => 'ZXROS',
                'auth_protocol' => 'PAP',
                'acct_interim_support' => true,
                'acct_interim_interval_default' => 900,
                'coa_rfc5176_support' => true,
                'coa_port' => 3799,
                'rate_limit_vsa_format' => 'zte-rate',
                'rate_limit_vsa_mapping' => [
                    'download' => 'ZTE-Rate-Ctrl-Scr-Down',
                    'upload' => 'ZTE-Rate-Ctrl-Scr-Up',
                ],
                'pppoe_support' => true,
                'ipoe_support' => true,
                'cgnat_log_format' => 'rfc5176',
                'bng_capabilities' => ['pppoe', 'ipoe', 'dhcpv4', 'dhcpv6', 'l2tp', 'ipv6'],
                'dictionary_files' => ['dictionary.zte', 'dictionary'],
                'vsa_attributes' => [
                    'reply' => [
                        ['attribute' => 'ZTE-Rate-Ctrl-Scr-Up', 'op' => ':=', 'value' => '{up_kbps}'],
                        ['attribute' => 'ZTE-Rate-Ctrl-Scr-Down', 'op' => ':=', 'value' => '{down_kbps}'],
                        ['attribute' => 'Framed-Pool', 'op' => ':=', 'value' => '{pool}'],
                    ],
                    'coa' => [
                        ['attribute' => 'ZTE-Rate-Ctrl-Scr-Up', 'op' => ':=', 'value' => '{up_kbps}'],
                        ['attribute' => 'ZTE-Rate-Ctrl-Scr-Down', 'op' => ':=', 'value' => '{down_kbps}'],
                    ],
                ],
                'code_status' => 'IMPLEMENTED',
                'hardware_lab_status' => 'MOCKED',
                'is_active' => true,
            ],

            // 6. Nokia SROS / 7750 SR (NEW)
            [
                'vendor_key' => 'nokia_sros',
                'vendor_name' => 'Nokia',
                'os_family' => 'SROS',
                'auth_protocol' => 'PAP',
                'acct_interim_support' => true,
                'acct_interim_interval_default' => 900,
                'coa_rfc5176_support' => true,
                'coa_port' => 3799,
                'rate_limit_vsa_format' => 'nokia-alc-rate',
                'rate_limit_vsa_mapping' => [
                    'download' => 'Alcatel-Subscriber-Qos-Profile-Name (egress)',
                    'upload' => 'Alcatel-Subscriber-Qos-Profile-Name (ingress)',
                ],
                'pppoe_support' => true,
                'ipoe_support' => true,
                'cgnat_log_format' => 'nokia-alc-cgnat',
                'bng_capabilities' => ['pppoe', 'ipoe', 'l2tp', 'dhcpv4', 'dhcpv6', 'radius_proxy', 'ipv6', 'cgnat', 'sr-mpls'],
                'dictionary_files' => ['dictionary.alcatel', 'dictionary.nokia', 'dictionary'],
                'vsa_attributes' => [
                    'reply' => [
                        ['attribute' => 'Alcatel-Subscriber-Qos-Profile-Name', 'op' => ':=', 'value' => 'QOS-UP-{up_str}_DOWN-{down_str}'],
                        ['attribute' => 'Alcatel-Interim-Interval', 'op' => ':=', 'value' => '900'],
                        ['attribute' => 'Framed-Pool', 'op' => ':=', 'value' => '{pool}'],
                    ],
                    'coa' => [
                        ['attribute' => 'Alcatel-Subscriber-Qos-Profile-Name', 'op' => ':=', 'value' => 'QOS-UP-{up_str}_DOWN-{down_str}'],
                    ],
                ],
                'code_status' => 'IMPLEMENTED',
                'hardware_lab_status' => 'MOCKED',
                'is_active' => true,
            ],

            // 7. Accel-PPP (existing, kept for compatibility)
            [
                'vendor_key' => 'accel_ppp',
                'vendor_name' => 'Accel-PPP',
                'os_family' => 'Accel-PPP',
                'auth_protocol' => 'PAP',
                'acct_interim_support' => true,
                'acct_interim_interval_default' => 900,
                'coa_rfc5176_support' => true,
                'coa_port' => 3799,
                'rate_limit_vsa_format' => 'accel-rate',
                'rate_limit_vsa_mapping' => [
                    'download' => 'PPPD-Downstream-Speed-Limit',
                    'upload' => 'PPPD-Upstream-Speed-Limit',
                ],
                'pppoe_support' => true,
                'ipoe_support' => true,
                'cgnat_log_format' => 'rfc5176',
                'bng_capabilities' => ['pppoe', 'ipoe', 'l2tp', 'pptp', 'sstp', 'dhcpv4', 'dhcpv6'],
                'dictionary_files' => ['dictionary.accel', 'dictionary'],
                'vsa_attributes' => [
                    'reply' => [
                        ['attribute' => 'PPPD-Upstream-Speed-Limit', 'op' => ':=', 'value' => '{up_kbps}'],
                        ['attribute' => 'PPPD-Downstream-Speed-Limit', 'op' => ':=', 'value' => '{down_kbps}'],
                        ['attribute' => 'Framed-Pool', 'op' => ':=', 'value' => '{pool}'],
                    ],
                    'coa' => [
                        ['attribute' => 'PPPD-Upstream-Speed-Limit', 'op' => ':=', 'value' => '{up_kbps}'],
                        ['attribute' => 'PPPD-Downstream-Speed-Limit', 'op' => ':=', 'value' => '{down_kbps}'],
                    ],
                ],
                'code_status' => 'IMPLEMENTED & TESTED',
                'hardware_lab_status' => 'VERIFIED',
                'is_active' => true,
            ],

            // 8. OLT TR-069 / GPON / XGS-PON (existing, kept for compatibility)
            [
                'vendor_key' => 'olt_tr069',
                'vendor_name' => 'OLT TR-069',
                'os_family' => 'TR-069',
                'auth_protocol' => 'PAP',
                'acct_interim_support' => true,
                'acct_interim_interval_default' => 900,
                'coa_rfc5176_support' => false,
                'coa_port' => 3799,
                'rate_limit_vsa_format' => 'erx-policy',
                'rate_limit_vsa_mapping' => [
                    'download' => 'ERX-Egress-Policy-Name (DBA)',
                    'upload' => 'ERX-Ingress-Policy-Name (DBA)',
                ],
                'pppoe_support' => false,
                'ipoe_support' => false,
                'cgnat_log_format' => null,
                'bng_capabilities' => ['gpon', 'xgspon', 'tr069', 'dba'],
                'dictionary_files' => ['dictionary.erx', 'dictionary'],
                'vsa_attributes' => [
                    'reply' => [
                        ['attribute' => 'ERX-Ingress-Policy-Name', 'op' => ':=', 'value' => 'DBA-UP-{up_str}'],
                        ['attribute' => 'ERX-Egress-Policy-Name', 'op' => ':=', 'value' => 'DBA-DOWN-{down_str}'],
                        ['attribute' => 'Framed-Pool', 'op' => ':=', 'value' => '{pool}'],
                    ],
                    'coa' => [],
                ],
                'code_status' => 'IMPLEMENTED & TESTED',
                'hardware_lab_status' => 'PARTIAL',
                'is_active' => true,
            ],
        ];

        foreach ($profiles as $profile) {
            VendorProfile::updateOrCreate(
                ['vendor_key' => $profile['vendor_key']],
                $profile
            );
        }

        $this->command?->info('Vendor profiles seeded: ' . count($profiles) . ' vendors');
    }
}
