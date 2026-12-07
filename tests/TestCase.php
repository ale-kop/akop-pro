<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        /*
         * No test reaches the network. The queue is `sync` here, so a job a test
         * never thought about runs for real, with whatever credentials the
         * developer's `.env` holds: a notice added to unpairing was delivered to
         * a person that way, from tests that only looked at the database.
         */
        Http::preventStrayRequests();

        /*
         * `/customers/{id}` is the customer list with that customer's panel
         * open over it, so the page also carries the list — every customer's
         * name and, for their line's owner, their last message. A test about
         * one customer's content asserted against the whole page would see the
         * list too: green for a message the timeline lost, red for a word the
         * list legitimately shows. `->customerPanel()` narrows the response to
         * the panel, and fails when there is none.
         */
        TestResponse::macro('customerPanel', function () {
            /** @var TestResponse $this */
            $html = $this->getContent();
            $start = strpos($html, '<aside id="side-panel"');
            $end = strrpos($html, '</aside>');

            Assert::assertNotFalse($start, 'The page has no side panel.');
            Assert::assertStringContainsString('data-panel-content', substr($html, $start, $end - $start), 'The side panel was not drawn open.');

            return TestResponse::fromBaseResponse(new Response(substr($html, $start, $end - $start + strlen('</aside>')), $this->getStatusCode()));
        });
    }
}
