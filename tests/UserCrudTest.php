<?php

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

class UserCrudTest extends TestCase
{
    #[RunInSeparateProcess]
    public function test_user_management(): void
    {
        $argv = [__FILE__, dirname(__DIR__).'/vendor/autoload.php'];
        $this->expectOutputRegex('/PASS: User deletion persists/');
        require __DIR__.'/user-crud.php';
    }
}
