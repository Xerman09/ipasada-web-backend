<?php

namespace Tests\Feature;

use App\Support\SentryScrub;
use RuntimeException;
use Sentry\Breadcrumb;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\SentrySdk;
use Sentry\State\Scope;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Sentry\UserDataBag;
use Tests\TestCase;

/** Phase 32.2: errors reach Sentry, without personal data. */
class ErrorReportingTest extends TestCase
{
    /** @var list<Event> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        $sent = &$this->sent;
        $transport = new class($sent) implements TransportInterface
        {
            public function __construct(private array &$sent) {}

            public function send(Event $event): Result
            {
                $this->sent[] = $event;

                return new Result(ResultStatus::success(), $event);
            }

            public function close(?int $timeout = null): Result
            {
                return new Result(ResultStatus::success());
            }
        };

        // The same options config/sentry.php gives the real client, with a transport that keeps events.
        $client = ClientBuilder::create([
            'dsn' => 'https://public@o0.ingest.sentry.io/1',
            'send_default_pii' => config('sentry.send_default_pii'),
            'before_send' => config('sentry.before_send'),
            'before_breadcrumb' => config('sentry.before_breadcrumb'),
        ])->setTransport($transport)->getClient();
        SentrySdk::getCurrentHub()->bindClient($client);
    }

    public function test_an_unhandled_error_is_reported_without_personal_data(): void
    {
        SentrySdk::getCurrentHub()->configureScope(function (Scope $scope) {
            $scope->setUser(UserDataBag::createFromUserIdentifier('u-1')->setEmail('juan@example.ph'));
            $scope->setExtra('input', ['phone_number' => '+639171234567']);
        });
        SentrySdk::getCurrentHub()->addBreadcrumb(new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'log',
            'Booking from 09171234567 at 14.59951,120.98422', ['input' => ['lat' => 14.59951]]));

        report(new RuntimeException('No account for +639171234567 near 14.59951'));

        $this->assertCount(1, $this->sent, 'the exception handler sends unhandled errors to Sentry');
        $event = $this->sent[0];
        $this->assertSame('No account for [phone] near [coord]', $event->getExceptions()[0]->getValue());
        $this->assertNull($event->getUser());
        $this->assertSame([], $event->getExtra());
        $this->assertSame('console', $event->getTags()['area']);

        $crumb = collect($event->getBreadcrumbs())->firstWhere(fn (Breadcrumb $b) => $b->getCategory() === 'log');
        $this->assertSame('Booking from [phone] at [coord],[coord]', $crumb->getMessage());
        $this->assertSame([], $crumb->getMetadata());
    }

    public function test_requests_lose_their_body_headers_and_query_string(): void
    {
        $event = Event::createEvent();
        $event->setRequest([
            'url' => 'https://portal.example.ph/api/v1/estimate?lat=14.59951&phone=09171234567',
            'method' => 'POST',
            'data' => ['phone_number' => '+639171234567'],
            'cookies' => ['ipasada_session' => 'x'],
            'headers' => ['Authorization' => ['Bearer t']],
        ]);

        $out = SentryScrub::event($event);

        $this->assertSame(['url' => 'https://portal.example.ph/api/v1/estimate', 'method' => 'POST'], $out->getRequest());
    }

    public function test_reports_are_off_without_a_dsn(): void
    {
        $this->assertEmpty(config('sentry.dsn'), 'tests never report (phpunit.xml empties the DSN)');
        $this->assertFalse(config('sentry.send_default_pii'));
    }
}
