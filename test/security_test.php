<?php
/**
 * Unit tests for PSSH input validation and SSH config export hardening.
 */

define('PSSH_NO_AUTORUN', true);
define('ERRORS', true);
define('PACKAGED', false);

require_once __DIR__ . '/../pssh';

$failures = 0;
$passes = 0;

function assert_true($cond, string $msg)
{
    global $failures, $passes;
    if ($cond) {
        $passes++;
    } else {
        $failures++;
        fwrite(STDERR, "FAIL: $msg\n");
    }
}

function assert_throws(callable $fn, string $msg)
{
    global $failures, $passes;
    try {
        $fn();
        $failures++;
        fwrite(STDERR, "FAIL (no exception): $msg\n");
    } catch (Throwable $e) {
        $passes++;
    }
}

// 1. Alias validation
assert_true(PSSH::isValidAlias('web-01.example.com'), 'valid hostname alias');
assert_true(PSSH::isValidAlias('app_prod:22'), 'valid alias with underscore/colon');
assert_true(!PSSH::isValidAlias(''), 'reject empty alias');
assert_true(!PSSH::isValidAlias('-oProxyCommand=id'), 'reject leading dash option');
assert_true(!PSSH::isValidAlias("host;id"), 'reject semicolon in alias');
assert_true(!PSSH::isValidAlias("host\$(id)"), 'reject command substitution in alias');
assert_true(!PSSH::isValidAlias("host\nProxyCommand id"), 'reject newline in alias');
assert_true(!PSSH::isValidAlias("host name"), 'reject space in alias');

// 2. SSH public key validation & payload builder
$valid_key = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl dev@example';
assert_true(PSSH::isValidSshPublicKey($valid_key), 'accept valid ed25519 key');
assert_true(!PSSH::isValidSshPublicKey($valid_key . "\nssh-ed25519 AAAA"), 'reject multiline key');
assert_true(!PSSH::isValidSshPublicKey("'; id; #"), 'reject non-key string');
assert_true(!PSSH::isValidSshPublicKey(''), 'reject empty key');

$payload = PSSH::buildAuthorizedKeysPayload("team-alpha\ninjected", [
    'eng' => [
        'alice' => [
            'keys' => [
                ['key' => $valid_key],
            ],
        ],
    ],
]);
assert_true(strpos($payload, '# BEGIN - team-alpha injected') !== false, 'identifier newlines stripped');
assert_true(strpos($payload, $valid_key . "\n") !== false, 'valid key included in payload');

assert_throws(function () {
    PSSH::buildAuthorizedKeysPayload('team', [
        'eng' => [
            'mallory' => [
                'keys' => [
                    ['key' => "ssh-rsa AAAA\ncommand=\"/bin/sh\" ssh-rsa BBBB"],
                ],
            ],
        ],
    ]);
}, 'reject invalid multiline team key');

// 3. Git sync remote validation
assert_true(PSSH::isValidGitSyncRemote('git@github.com:user/repo.git'), 'accept valid git@ remote');
assert_true(!PSSH::isValidGitSyncRemote('git@github.com:user/repo.git;id'), 'reject shell metachar in remote');
assert_true(!PSSH::isValidGitSyncRemote('git@github.com:user/repo.git $(id)'), 'reject whitespace/subst in remote');
assert_true(!PSSH::isValidGitSyncRemote('https://github.com/user/repo.git'), 'reject non-git@ remote');

// 4. SSH config directive & newline injection protection
assert_true(PSSH_Config::isSafeSshConfigToken('10.0.0.1'), 'safe IP token');
assert_true(!PSSH_Config::isSafeSshConfigToken("10.0.0.1\nProxyCommand id"), 'reject LF in token');
assert_true(!PSSH_Config::isSafeSshConfigToken("10.0.0.1\rProxyCommand id"), 'reject CR in token');
assert_true(!PSSH_Config::isSafeSshConfigToken("10.0.0.1\0bad"), 'reject NUL in token');

assert_true(PSSH_Config::isAllowedSshDirective('HostName'), 'allow HostName');
assert_true(PSSH_Config::isAllowedSshDirective('User'), 'allow User');
assert_true(PSSH_Config::isAllowedSshDirective('Port'), 'allow Port');
assert_true(!PSSH_Config::isAllowedSshDirective('ProxyCommand'), 'block ProxyCommand');
assert_true(!PSSH_Config::isAllowedSshDirective('LocalCommand'), 'block LocalCommand');
assert_true(!PSSH_Config::isAllowedSshDirective('PermitLocalCommand'), 'block PermitLocalCommand');
assert_true(!PSSH_Config::isAllowedSshDirective('Match'), 'block Match');
assert_true(!PSSH_Config::isAllowedSshDirective('Include'), 'block Include');

$dummy_console = new class extends Console_Abstract {
    public function __construct() {}
    public function log($message, $level = 0) {}
    public function warn($message, $exit = false) {}
};
$cfg = new PSSH_Config($dummy_console);

$good_host = $cfg->writeSSHHost('prod-web', [
    'ssh' => [
        'hostname' => '192.0.2.10',
        'user' => 'deploy',
        'port' => '22',
    ],
]);
assert_true(strpos($good_host, "Host prod-web\n") === 0, 'writeSSHHost writes valid host');
assert_true(strpos($good_host, "    HostName 192.0.2.10\n") !== false, 'writeSSHHost writes HostName');

assert_throws(function () use ($cfg) {
    $cfg->writeSSHHost("prod\nProxyCommand id", ['ssh' => ['hostname' => '192.0.2.10']]);
}, 'writeSSHHost rejects newline in alias');

assert_throws(function () use ($cfg) {
    $cfg->writeSSHHost('prod', ['ssh' => ['hostname' => "192.0.2.10\nProxyCommand id"]]);
}, 'writeSSHHost rejects newline in directive value');

assert_throws(function () use ($cfg) {
    $cfg->writeSSHHost('prod', ['ssh' => ['proxycommand' => 'nc %h %p']]);
}, 'writeSSHHost blocks ProxyCommand directive');

// 5. Regex quoting in search()
$ref = new ReflectionProperty(PSSH_Config::class, 'data');
$ref->setAccessible(true);
$ref->setValue($cfg, [
    'hosts' => [
        'web-1' => ['pssh' => ['alias' => 'web-1'], 'ssh' => ['hostname' => '192.0.2.1', 'user' => 'ubuntu']],
    ],
]);
// Calling search with regex metacharacters should not produce preg_match_all warnings or fail
$err_triggered = false;
set_error_handler(function () use (&$err_triggered) {
    $err_triggered = true;
    return true;
});
$res = $cfg->search('`([a-z+`');
restore_error_handler();
assert_true(!$err_triggered && is_array($res), 'search() safely quotes regex metacharacters');

echo "PSSH security tests: $passes passed, $failures failed\n";
exit($failures > 0 ? 1 : 0);
