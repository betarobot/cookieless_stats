<?php

namespace Drupal\Tests\cookieless_stats\Unit;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\cookieless_stats\Controller\HitController;
use Drupal\cookieless_stats\ErrorRecorder;
use Drupal\cookieless_stats\Tracker;
use Drupal\Core\State\StateInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests that the hit controller never fails and rate-limits error storage.
 */
#[Group('cookieless_stats')]
class HitControllerTest extends UnitTestCase {

  /**
   * Builds a controller whose tracker always throws.
   */
  protected function controller(StateInterface $state, TimeInterface $time, ?\Throwable $e = NULL): HitController {
    $tracker = $this->createStub(Tracker::class);
    $tracker->method('record')->willThrowException($e ?? new \RuntimeException('boom'));
    return new HitController($tracker, new ErrorRecorder($state, $time));
  }

  /**
   * Builds an array-backed state stub.
   */
  protected function state(array &$store): StateInterface {
    $state = $this->createStub(StateInterface::class);
    $state->method('get')->willReturnCallback(function ($key, $default = NULL) use (&$store) {
      return $store[$key] ?? $default;
    });
    $state->method('set')->willReturnCallback(function ($key, $value) use (&$store) {
      $store[$key] = $value;
    });
    return $state;
  }

  /**
   * Tests the error record and its hourly limit.
   */
  public function testErrorStoredOncePerHour(): void {
    $store = [];
    $writes = 0;
    $state = $this->createMock(StateInterface::class);
    $state->method('get')->willReturnCallback(function ($key, $default = NULL) use (&$store) {
      return $store[$key] ?? $default;
    });
    $state->method('set')->willReturnCallback(function ($key, $value) use (&$store, &$writes) {
      $store[$key] = $value;
      $writes++;
    });
    $now = 10000;
    $time = $this->createStub(TimeInterface::class);
    $time->method('getRequestTime')->willReturnCallback(function () use (&$now) {
      return $now;
    });
    $controller = $this->controller($state, $time, new \RuntimeException(str_repeat('é', 300)));

    foreach ([0, 60, 3599, 3600] as $offset) {
      $now = 10000 + $offset;
      $response = $controller->collect(Request::create('/_c/e', 'POST'));
      $this->assertSame(204, $response->getStatusCode());
      $this->assertSame('', $response->getContent());
    }
    $this->assertSame(2, $writes);
    $error = $store['cookieless_stats.last_error'];
    $this->assertSame(['time', 'class', 'message'], array_keys($error));
    $this->assertSame(13600, $error['time']);
    $this->assertSame(\RuntimeException::class, $error['class']);
    $this->assertSame(200, mb_strlen($error['message']));
  }

  /**
   * Tests that the controller has no logger, which would record the IP.
   */
  public function testNoLoggerDependency(): void {
    foreach ([HitController::class, ErrorRecorder::class] as $class) {
      foreach ((new \ReflectionClass($class))->getConstructor()->getParameters() as $parameter) {
        $this->assertStringNotContainsString('Logger', (string) $parameter->getType());
      }
    }
  }

  /**
   * Tests that failures while reporting a failure are swallowed.
   */
  public function testStateFailureStillReturns204(): void {
    $state = $this->createStub(StateInterface::class);
    $state->method('get')->willThrowException(new \RuntimeException('db down'));
    $state->method('set')->willThrowException(new \RuntimeException('db down'));
    $time = $this->createStub(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(10000);
    $response = $this->controller($state, $time)->collect(Request::create('/_c/e', 'POST'));
    $this->assertSame(204, $response->getStatusCode());
    $this->assertSame('', $response->getContent());
  }

}
