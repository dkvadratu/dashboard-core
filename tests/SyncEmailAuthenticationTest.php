<?php

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

class SyncEmailAuthenticationTest extends TestCase
{
    #[RunInSeparateProcess]
    public function test_mfa_mail_bypasses_the_database_queue(): void
    {
        $this->expectOutputString("PASS: 2FA mail delivered synchronously with database as the default queue.\n");
        require __DIR__.'/sync-email-authentication.php';
    }
}
