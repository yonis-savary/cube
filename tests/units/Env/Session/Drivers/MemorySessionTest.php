<?php

namespace Cube\Tests\Units\Env\Session\Drivers;

use Cube\Env\Session;
use Cube\Env\Session\Drivers\MemorySession;
use Cube\Env\Session\SessionConfiguration;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
class MemorySessionTest extends TestCase
{
    public function testGetFallsBackOnTheGivenDefault()
    {
        $session = $this->newSession();

        $this->assertNull($session->get('cart'));
        $this->assertEquals('empty', $session->get('cart', 'empty'));

        $session->set('cart', 'content');
        $this->assertEquals('content', $session->get('cart', 'empty'));
    }

    public function testHasAndUnset()
    {
        $session = $this->newSession();

        $this->assertFalse($session->has('cart'));

        $session->set('cart', null);
        $this->assertTrue($session->has('cart'));
        $this->assertNull($session->get('cart', 'empty'));

        $session->unset('cart');
        $this->assertFalse($session->has('cart'));
    }

    public function testClearEmptiesEveryKey()
    {
        $session = $this->newSession();
        $session->set('cart', ['a-product']);
        $session->set('currency', 'EUR');

        $session->clear();

        $this->assertFalse($session->has('cart'));
        $this->assertFalse($session->has('currency'));
    }

    public function testRegenerateIdKeepsTheValues()
    {
        $session = $this->newSession();
        $session->set('cart', ['a-product']);

        $session->regenerateId();

        $this->assertEquals(['a-product'], $session->get('cart'));
    }

    public function testTwoSessionsOnOneConfigurationShareNothing()
    {
        $configuration = new SessionConfiguration(driver: new MemorySession());
        $first = new Session($configuration);
        $second = new Session($configuration);

        $first->set('cart', ['a-product']);

        $this->assertFalse($second->has('cart'));
        $this->assertFalse($configuration->driver->has('cart'));
    }

    public function testThePhpSessionIsLeftAlone()
    {
        $status = session_status();

        $this->newSession()->set('cart', ['a-product']);

        $this->assertEquals($status, session_status());
        $this->assertArrayNotHasKey('cart', $_SESSION['cube']['cube'] ?? []);
    }

    protected function newSession(): Session
    {
        return new Session(new SessionConfiguration(driver: new MemorySession()));
    }
}
