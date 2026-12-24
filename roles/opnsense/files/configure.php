<?php
// Apply the dedicated K3s router's interface and firewall configuration.
require_once('/usr/local/etc/inc/config.inc');
require_once('/usr/local/etc/inc/auth.inc');

$intent = json_decode(file_get_contents(getenv('OPNSENSE_INTENT')), true, 512, JSON_THROW_ON_ERROR);
$before = $config;
$interfaces = [
    'lan' => ['enable' => '1', 'if' => 'vtnet0', 'descr' => 'LAN', 'ipaddr' => $intent['lan_ip'], 'subnet' => '24'],
];
foreach ($intent['networks'] as $network) {
    $interfaces[$network['interface']] = [
        'enable' => '1', 'if' => $network['device'], 'descr' => $network['name'],
        'ipaddr' => $network['gateway'], 'subnet' => '24',
    ];
}
if (isset($config['interfaces']['lo0'])) {
    $interfaces['lo0'] = $config['interfaces']['lo0'];
}
$config['interfaces'] = $interfaces;
$config['system']['hostname'] = 'opnsense';
$config['system']['domain'] = 'taylor.lan';
$config['system']['dnsserver'] = [$intent['dns']];
unset($config['system']['dnsallowoverride'], $config['system']['ipv6allow'], $config['trigger_initial_wizard']);
$config['system']['ssh'] = ['enabled' => 'enabled', 'group' => ['admins'], 'permitrootlogin' => '1', 'interfaces' => 'lan'];
$config['system']['webgui']['interfaces'] = 'lan';
unset($config['dnsmasq']['enable'], $config['unbound']['enable'], $config['dhcpd'], $config['dhcpdv6'], $config['radvd']);
$config['nat']['outbound']['mode'] = 'disabled';
$config['OPNsense']['Gateways'] = [
    '@attributes' => ['version' => '1.0.0'],
    'gateway_item' => [[
        '@attributes' => ['uuid' => 'f121ec54-c243-4f79-8d14-8957958d20a9'],
        'name' => 'ASUS', 'interface' => 'lan', 'gateway' => $intent['upstream'],
        'ipprotocol' => 'inet', 'disabled' => '0', 'defaultgw' => '1',
        'monitor_disable' => '1', 'priority' => '255', 'weight' => '1',
    ]],
];
foreach ($config['system']['user'] as &$account) {
    if ($account['name'] === 'root') {
        if (isset($intent['bootstrap_password'])) {
            local_user_set_password($account, $intent['bootstrap_password']);
        }
        if (isset($intent['controller_key'])) {
            $account['authorizedkeys'] = base64_encode(
                'from="' . $intent['controller_ip'] . '" ' . $intent['controller_key']
            );
        }
    }
}
unset($account);

$rules = [];
function add_rule($iface, $source, $destination, $protocol, $port, $label, $action = 'pass')
{
    global $rules;
    $id = count($rules) + 1;
    $rules[] = [
        '@attributes' => ['uuid' => sprintf('ad74d539-bd3b-4c14-ad11-%012d', $id)],
        'enabled' => '1', 'sequence' => (string)$id, 'action' => $action,
        'quick' => '1', 'interface' => $iface, 'direction' => 'in',
        'ipprotocol' => 'inet', 'protocol' => $protocol,
        'source_net' => $source, 'destination_net' => $destination,
        'destination_port' => $port, 'statetype' => 'keep', 'description' => $label,
    ];
}

foreach ($intent['networks'] as $network) {
    $source = $network['subnet'];
    $iface = $network['interface'];
    foreach (['tcp', 'udp'] as $protocol) {
        add_rule($iface, $source, $intent['dns'], $protocol, '53', 'Technitium DNS');
    }
    foreach ($intent['https_services'] as $address => $service) {
        add_rule($iface, $source, $address, 'tcp', '443', $service);
    }
    add_rule($iface, $source, $network['postgres'], 'tcp', '5432', 'Environment PostgreSQL');
    add_rule($iface, $source, $intent['github_git_network'], 'tcp', '22', 'GitHub GitOps SSH');
    if (isset($intent['alerting_host'])) {
        add_rule($iface, $source, $intent['alerting_host'], 'tcp', $intent['alertmanager_port'], 'NAS Alertmanager');
    }
    foreach ($intent['internal_networks'] as $internal) {
        add_rule($iface, $source, $internal, 'any', '', 'Block other private destinations', 'block');
    }
    // Ubuntu 26.04 chrony uses NTS: TCP 4460 for key exchange, then UDP 123.
    add_rule($iface, $source, 'any', 'udp', '123', 'Internet NTP');
    add_rule($iface, $source, 'any', 'tcp', '4460', 'Internet NTS key exchange');
    foreach (['80', '443'] as $port) {
        add_rule($iface, $source, 'any', 'tcp', $port, 'Internet web access');
        add_rule('lan', '192.168.50.0/24', $network['ingress'], 'tcp', $port, 'K3s ingress');
    }
    if (isset($intent['alerting_host'])) {
        add_rule('lan', $intent['alerting_host'], $source, 'tcp', '6443', 'NAS alerting K3s API probe');
    }
    foreach ($intent['admin_hosts'] as $host) {
        foreach (['22', '6443'] as $port) {
            add_rule('lan', $host, $source, 'tcp', $port, 'K3s administration');
        }
    }
}
$config['filter'] = '';
$config['OPNsense']['Firewall']['Filter']['rules']['rule'] = $rules;
if ($config == $before) {
    echo "unchanged\n";
    exit(0);
}
if (!is_array(write_config('Apply Ansible K3s router configuration'))) {
    fwrite(STDERR, "Failed to save OPNsense configuration\n");
    exit(1);
}
echo "changed\n";
foreach (['interfaces', 'system', 'dnsmasq', 'unbound', 'dhcpd', 'dhcpdv6', 'radvd'] as $section) {
    if (($config[$section] ?? null) != ($before[$section] ?? null)) {
        echo "reboot-required\n";
        exit(0);
    }
}
if ($config['OPNsense']['Gateways'] != ($before['OPNsense']['Gateways'] ?? null)) {
    echo "reboot-required\n";
}
