<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../mini-wp-toolkit/src/RemoteOriginCertificateInstaller.php';
require_once __DIR__ . '/../mini-wp-toolkit/src/AaPanelClient.php';

class RemoteOriginCertificateInstallerTest extends TestCase
{
    public function testAaPanelSslActionsUseTheLegacySiteRoute(): void
    {
        $url = AaPanelClient::buildLegacyRequestUrl(
            'https://panel.example.com:21592/apsess_test/v2',
            '/site?action=SetSSL'
        );

        $this->assertSame(
            'https://panel.example.com:21592/apsess_test/site?action=SetSSL',
            $url
        );
    }

    public function testAaPanelRequestsArePinnedToVpsLoopback(): void
    {
        $method = new ReflectionMethod(RemoteOriginCertificateInstaller::class, 'buildAaPanelConnectTo');
        $method->setAccessible(true);

        $ipv4Target = $method->invoke(null, 'panel.example.com', 21592, false);
        $ipv6Target = $method->invoke(null, '2001:db8::1', 21592, true);

        $this->assertSame('panel.example.com:21592:127.0.0.1:21592', $ipv4Target);
        $this->assertSame('[2001:db8::1]:21592:[::1]:21592', $ipv6Target);
    }

    public function testLocalAaPanelHttpsCallBypassesOnlyTheCertificateCheck(): void
    {
        $method = new ReflectionMethod(RemoteOriginCertificateInstaller::class, 'buildAaPanelCurlCommand');
        $method->setAccessible(true);

        $httpsCommand = $method->invoke(null, '/tmp/request.curl', true);
        $httpCommand = $method->invoke(null, '/tmp/request.curl', false);

        $this->assertSame("curl --disable --insecure --config '/tmp/request.curl'", $httpsCommand);
        $this->assertSame("curl --disable --config '/tmp/request.curl'", $httpCommand);
    }

    public function testExtractsNestedAaPanelErrorMessagesWithoutArrayCasting(): void
    {
        $method = new ReflectionMethod(RemoteOriginCertificateInstaller::class, 'extractAaPanelMessage');
        $method->setAccessible(true);

        $message = $method->invoke(null, [
            'error' => 'Certificate was rejected',
            'details' => ['message' => 'The private key does not match.'],
        ]);

        $this->assertSame(
            'Certificate was rejected; The private key does not match.',
            $message
        );
    }

    public function testAddsHttpsToTheMatchingAaPanelServerBlock(): void
    {
        $config = "server {\n"
            . "    listen 80;\n"
            . "    server_name example.com www.example.com;\n"
            . "    root /www/wwwroot/example.com;\n"
            . "    location / {\n"
            . "        try_files \$uri \$uri/ =404;\n"
            . "    }\n"
            . "}\n";

        $updated = RemoteOriginCertificateInstaller::buildNginxConfig(
            $config,
            'example.com',
            '/www/server/panel/vhost/cert/example.com/fullchain.pem',
            '/www/server/panel/vhost/cert/example.com/privkey.pem'
        );

        $this->assertStringContainsString("listen 443 ssl;\n", $updated);
        $this->assertStringContainsString(
            "ssl_certificate /www/server/panel/vhost/cert/example.com/fullchain.pem;\n",
            $updated
        );
        $this->assertStringContainsString(
            "ssl_certificate_key /www/server/panel/vhost/cert/example.com/privkey.pem;\n",
            $updated
        );
        $this->assertStringContainsString("try_files \$uri \$uri/ =404;", $updated);
        $this->assertStringNotContainsString('rewrite /wp-admin$', $updated);
    }

    public function testAddsWildcardHostnameToTheSslVhostWithoutDuplicatingIt(): void
    {
        $config = "server {\n"
            . "    listen 80;\n"
            . "    server_name example.com www.example.com;\n"
            . "}\n";

        $updated = RemoteOriginCertificateInstaller::buildNginxConfig(
            $config,
            'example.com',
            '/new/fullchain.pem',
            '/new/privkey.pem'
        );
        $updatedAgain = RemoteOriginCertificateInstaller::buildNginxConfig(
            $updated,
            'example.com',
            '/new/fullchain.pem',
            '/new/privkey.pem'
        );

        $this->assertStringContainsString(
            'server_name example.com www.example.com *.example.com;',
            $updated
        );
        $this->assertSame(1, substr_count($updatedAgain, '*.example.com'));
    }

    public function testReplacesExistingCertificatePathsAndPreservesHttpsListener(): void
    {
        $config = "server {\n"
            . "    listen 80;\n"
            . "    listen 443 ssl http2;\n"
            . "    server_name example.com;\n"
            . "    ssl_certificate /old/fullchain.pem;\n"
            . "    ssl_certificate_key /old/privkey.pem;\n"
            . "}\n";

        $updated = RemoteOriginCertificateInstaller::buildNginxConfig(
            $config,
            'example.com',
            '/new/fullchain.pem',
            '/new/privkey.pem'
        );

        $this->assertStringContainsString('listen 443 ssl http2;', $updated);
        $this->assertStringContainsString('ssl_certificate /new/fullchain.pem;', $updated);
        $this->assertStringContainsString('ssl_certificate_key /new/privkey.pem;', $updated);
        $this->assertStringNotContainsString('/old/', $updated);
        $this->assertSame(1, substr_count($updated, 'listen 443'));
    }

    public function testAddsForceHttpsOnlyToMatchingHttpServerBlockAndCanDisableIt(): void
    {
        $config = "server {\n"
            . "    listen 80;\n"
            . "    server_name example.com www.example.com;\n"
            . "}\n"
            . "server {\n"
            . "    listen 443 ssl;\n"
            . "    server_name example.com www.example.com;\n"
            . "}\n";

        $updated = RemoteOriginCertificateInstaller::buildNginxConfig(
            $config,
            'example.com',
            '/new/fullchain.pem',
            '/new/privkey.pem',
            true
        );

        $this->assertSame(1, substr_count($updated, '# Mini WP Toolkit: Force HTTPS'));
        $this->assertSame(1, substr_count($updated, 'return 301 https://$host$request_uri;'));
        $this->assertSame(2, substr_count($updated, '*.example.com'));
        $this->assertLessThan(
            strpos($updated, 'listen 443 ssl;'),
            strpos($updated, '# Mini WP Toolkit: Force HTTPS')
        );

        $reenabled = RemoteOriginCertificateInstaller::buildNginxConfig(
            $updated,
            'example.com',
            '/new/fullchain.pem',
            '/new/privkey.pem',
            true
        );
        $this->assertSame(1, substr_count($reenabled, '# Mini WP Toolkit: Force HTTPS'));
        $this->assertSame(1, substr_count($reenabled, 'return 301 https://$host$request_uri;'));

        $disabled = RemoteOriginCertificateInstaller::buildNginxConfig(
            $reenabled,
            'example.com',
            '/new/fullchain.pem',
            '/new/privkey.pem'
        );
        $this->assertStringNotContainsString('# Mini WP Toolkit: Force HTTPS', $disabled);
        $this->assertStringNotContainsString('return 301 https://$host$request_uri;', $disabled);
    }

    public function testForceHttpsCanBeAppliedAfterSslConfigurationIsInstalled(): void
    {
        $config = "server {\n"
            . "    listen 80;\n"
            . "    server_name example.com;\n"
            . "}\n";

        $sslConfig = RemoteOriginCertificateInstaller::buildNginxConfig(
            $config,
            'example.com',
            '/new/fullchain.pem',
            '/new/privkey.pem'
        );
        $httpsConfig = RemoteOriginCertificateInstaller::buildNginxConfig(
            $sslConfig,
            'example.com',
            '/new/fullchain.pem',
            '/new/privkey.pem',
            true
        );

        $this->assertStringContainsString('listen 443 ssl;', $sslConfig);
        $this->assertStringNotContainsString('# Mini WP Toolkit: Force HTTPS', $sslConfig);
        $this->assertStringContainsString('# Mini WP Toolkit: Force HTTPS', $httpsConfig);
        $this->assertStringContainsString('return 301 https://$host$request_uri;', $httpsConfig);
    }

    public function testForceHttpsRequiresAnHttpListener(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no HTTP port 80 listener');

        RemoteOriginCertificateInstaller::buildNginxConfig(
            "server {\n    listen 443 ssl;\n    server_name example.com;\n}\n",
            'example.com',
            '/new/fullchain.pem',
            '/new/privkey.pem',
            true
        );
    }

    public function testMovesLegacyVhostRewriteIntoAaPanelRewriteFileAndMergesExistingRules(): void
    {
        $config = "server {\n"
            . "    listen 80;\n"
            . "    server_name example.com;\n"
            . "    include /www/server/panel/vhost/rewrite/example.com.conf;\n"
            . "    rewrite /wp-admin\$ \$scheme://\$host\$uri/ permanent;\n"
            . "    location /\n"
            . "    {\n"
            . "        try_files \$uri \$uri/ =404;\n"
            . "        add_header X-Test enabled;\n"
            . "    }\n"
            . "}\n";
        $rewriteConfig = "rewrite ^/old-path$ /new-path permanent;\n";

        $updatedFiles = RemoteOriginCertificateInstaller::buildWordPressRewriteFiles(
            $config,
            $rewriteConfig,
            'example.com'
        );

        $this->assertStringContainsString(
            'include /www/server/panel/vhost/rewrite/example.com.conf;',
            $updatedFiles['nginx_config']
        );
        $this->assertStringNotContainsString('location /', $updatedFiles['nginx_config']);
        $this->assertStringNotContainsString('rewrite /wp-admin$', $updatedFiles['nginx_config']);
        $this->assertStringContainsString('rewrite ^/old-path$ /new-path permanent;', $updatedFiles['rewrite_config']);
        $this->assertStringContainsString('add_header X-Test enabled;', $updatedFiles['rewrite_config']);
        $this->assertSame(1, substr_count($updatedFiles['rewrite_config'], 'try_files $uri $uri/ /index.php?$args;'));
        $this->assertStringNotContainsString('try_files $uri $uri/ =404;', $updatedFiles['rewrite_config']);
        $this->assertSame(
            1,
            substr_count($updatedFiles['rewrite_config'], 'rewrite /wp-admin$ $scheme://$host$uri/ permanent;')
        );
    }

    public function testCreatesMissingRootLocationAndIsIdempotent(): void
    {
        $config = "server {\n"
            . "    listen 80;\n"
            . "    server_name example.com;\n"
            . "    include /www/server/panel/vhost/rewrite/example.com.conf;\n"
            . "    location /assets {\n"
            . "        expires 1d;\n"
            . "    }\n"
            . "}\n";

        $updated = RemoteOriginCertificateInstaller::buildWordPressRewriteFiles(
            $config,
            null,
            'example.com'
        );
        $updatedAgain = RemoteOriginCertificateInstaller::buildWordPressRewriteFiles(
            $updated['nginx_config'],
            $updated['rewrite_config'],
            'example.com'
        );

        $this->assertSame(1, substr_count($updatedAgain['rewrite_config'], 'location /' . "\n"));
        $this->assertSame(1, substr_count($updatedAgain['rewrite_config'], 'try_files $uri $uri/ /index.php?$args;'));
        $this->assertSame(
            1,
            substr_count($updatedAgain['rewrite_config'], 'rewrite /wp-admin$ $scheme://$host$uri/ permanent;')
        );
        $this->assertStringContainsString('location /assets {', $updatedAgain['nginx_config']);
    }

    public function testMovesRewriteOnlyFromTheSelectedHttpsBlock(): void
    {
        $config = "server {\n"
            . "    listen 80;\n"
            . "    server_name example.com;\n"
            . "    return 301 https://\$host\$request_uri;\n"
            . "}\n"
            . "server {\n"
            . "    listen 443 ssl;\n"
            . "    server_name example.com;\n"
            . "    include /www/server/panel/vhost/rewrite/example.com.conf;\n"
            . "    location / {\n"
            . "        try_files \$uri \$uri/ =404;\n"
            . "    }\n"
            . "}\n";

        $updated = RemoteOriginCertificateInstaller::buildWordPressRewriteFiles(
            $config,
            null,
            'example.com'
        );
        $httpsStart = strpos($updated['nginx_config'], 'listen 443 ssl;');
        $this->assertNotFalse($httpsStart);
        $httpBlock = substr($updated['nginx_config'], 0, $httpsStart);
        $httpsBlock = substr($updated['nginx_config'], $httpsStart);

        $this->assertStringNotContainsString('rewrite /wp-admin$', $httpBlock);
        $this->assertStringNotContainsString('location /', $httpsBlock);
        $this->assertStringContainsString('try_files $uri $uri/ /index.php?$args;', $updated['rewrite_config']);
        $this->assertStringContainsString(
            'rewrite /wp-admin$ $scheme://$host$uri/ permanent;',
            $updated['rewrite_config']
        );
    }

    public function testRefusesAmbiguousRootLocationBlocksForWordPressRewrite(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Multiple exact location / blocks');

        RemoteOriginCertificateInstaller::buildWordPressRewriteFiles(
            "server {\n"
                . "    listen 80;\n"
                . "    server_name example.com;\n"
                . "    include /www/server/panel/vhost/rewrite/example.com.conf;\n"
                . "    location / {\n"
                . "        try_files \$uri \$uri/ =404;\n"
                . "    }\n"
                . "    location / {\n"
                . "        try_files \$uri \$uri/ =403;\n"
                . "    }\n"
                . "}\n",
            null,
            'example.com'
        );
    }

    public function testRequiresTheAaPanelUrlRewriteInclude(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not include its URL Rewrite file');

        RemoteOriginCertificateInstaller::buildWordPressRewriteFiles(
            "server {\n    listen 80;\n    server_name example.com;\n}\n",
            null,
            'example.com'
        );
    }

    public function testRefusesConflictingCustomRootLocationDirectives(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('contain different custom location / directives');

        RemoteOriginCertificateInstaller::buildWordPressRewriteFiles(
            "server {\n"
                . "    listen 80;\n"
                . "    server_name example.com;\n"
                . "    include /www/server/panel/vhost/rewrite/example.com.conf;\n"
                . "    location / {\n"
                . "        add_header X-Vhost yes;\n"
                . "    }\n"
                . "}\n",
            "location / {\n    add_header X-Panel yes;\n}\n",
            'example.com'
        );
    }

    public function testRefusesToReplaceCustomWpAdminRewriteInUrlRewriteFile(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('custom /wp-admin rewrite exists in the aaPanel URL Rewrite file');

        RemoteOriginCertificateInstaller::buildWordPressRewriteFiles(
            "server {\n"
                . "    listen 80;\n"
                . "    server_name example.com;\n"
                . "    include /www/server/panel/vhost/rewrite/example.com.conf;\n"
                . "}\n",
            "rewrite /wp-admin\$ /custom-admin/ permanent;\n",
            'example.com'
        );
    }

    public function testRefusesToRemoveCustomWpAdminRewriteFromVhost(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('custom /wp-admin rewrite exists in the vhost');

        RemoteOriginCertificateInstaller::buildWordPressRewriteFiles(
            "server {\n"
                . "    listen 80;\n"
                . "    server_name example.com;\n"
                . "    include /www/server/panel/vhost/rewrite/example.com.conf;\n"
                . "    rewrite /wp-admin\$ /custom-admin/ permanent;\n"
                . "}\n",
            null,
            'example.com'
        );
    }

    public function testRefusesToChangeAnUnmatchedDomain(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not contain the requested domain');

        RemoteOriginCertificateInstaller::buildNginxConfig(
            "server {\n    listen 80;\n    server_name other.example.com;\n}\n",
            'example.com',
            '/new/fullchain.pem',
            '/new/privkey.pem'
        );
    }

    public function testChangesOnlyTheServerBlockThatMatchesTheDomain(): void
    {
        $config = "server {\n"
            . "    listen 80;\n"
            . "    server_name first.example.com;\n"
            . "}\n"
            . "server {\n"
            . "    listen 80;\n"
            . "    server_name example.com;\n"
            . "}\n";

        $updated = RemoteOriginCertificateInstaller::buildNginxConfig(
            $config,
            'example.com',
            '/new/fullchain.pem',
            '/new/privkey.pem'
        );

        $this->assertSame(1, substr_count($updated, 'listen 443 ssl;'));
        $this->assertSame(1, substr_count($updated, 'ssl_certificate /new/fullchain.pem;'));
        $this->assertSame(1, substr_count($updated, 'server_name first.example.com;'));
    }

    public function testRefusesAmbiguousVhosts(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Multiple aaPanel Nginx server blocks');

        RemoteOriginCertificateInstaller::buildNginxConfig(
            "server {\n    listen 80;\n    server_name example.com;\n}\n"
            . "server {\n    listen 80;\n    server_name example.com;\n}\n",
            'example.com',
            '/new/fullchain.pem',
            '/new/privkey.pem'
        );
    }
}
