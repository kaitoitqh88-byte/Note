<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../mini-wp-toolkit/src/VpsProfileRepository.php';

class VpsProfileRepositorySshTest extends TestCase
{
    public function testReadsSshCredentialsWithoutRequiringAaPanelApiKey(): void
    {
        $profileFile = tempnam(sys_get_temp_dir(), 'vps-profile-');
        if ($profileFile === false) {
            $this->fail('Could not create a temporary VPS profile.');
        }

        try {
            file_put_contents($profileFile, json_encode([[
                'ip' => '203.0.113.10',
                'password' => 'ssh-password',
                'ssh_port' => 2222,
            ]], JSON_THROW_ON_ERROR));
            $repository = new VpsProfileRepository($profileFile);
            $profile = $repository->getSshProfile('0');

            $this->assertSame('203.0.113.10', $profile['ip']);
            $this->assertSame('root', $profile['username']);
            $this->assertSame('ssh-password', $profile['password']);
            $this->assertSame(2222, $profile['ssh_port']);
        } finally {
            unlink($profileFile);
        }
    }
}
