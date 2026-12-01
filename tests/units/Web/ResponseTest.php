<?php

namespace Cube\Tests\Units\Web;

use Cube\Data\Bunch;
use Cube\Data\DateTimeConfiguration;
use Cube\Env\Configuration;
use Cube\Env\Environment;
use Cube\Env\Storage;
use Cube\Event\Events;
use Cube\Event\Events\DisplayingResponse;
use Cube\Tests\Units\Env\Classes\HasTemporaryStorage;
use Cube\Tests\Units\Env\Classes\SpyLogger;
use Cube\Web\Http\Configuration\CORSConfiguration;
use Cube\Web\Http\Request;
use Cube\Web\Http\Response;
use Cube\Web\Http\StatusCode;
use PHPUnit\Framework\TestCase;
use React\Http\Message\Response as ReactResponse;

/**
 * @internal
 */
class ResponseTest extends TestCase
{
    use HasTemporaryStorage;

    protected function setUp(): void
    {
        $this->setUpTemporaryStorage('response-test-');
    }

    protected function tearDown(): void
    {
        $this->tearDownTemporaryStorage();
    }

    public function testAResponseWithoutABodyIsEmpty()
    {
        $response = new Response();

        $this->assertEquals(StatusCode::NO_CONTENT, $response->getStatusCode());
        $this->assertEquals('', $response->getBody());
    }

    public function testFactoriesCarryTheirStatusCode()
    {
        $factories = [
            'ok' => StatusCode::OK,
            'created' => StatusCode::CREATED,
            'noContent' => StatusCode::NO_CONTENT,
            'partialContent' => StatusCode::PARTIAL_CONTENT,
            'badRequest' => StatusCode::BAD_REQUEST,
            'unauthorized' => StatusCode::UNAUTHORIZED,
            'forbidden' => StatusCode::FORBIDDEN,
            'notFound' => StatusCode::NOT_FOUND,
            'unprocessableContent' => StatusCode::UNPROCESSABLE_CONTENT,
            'internalServerError' => StatusCode::INTERNAL_SERVER_ERROR,
            'variantAlsoNegotiates' => StatusCode::VARIANT_ALSO_NEGOTIATES,
        ];

        foreach ($factories as $factory => $code) {
            $this->assertEquals($code, Response::{$factory}()->getStatusCode(), "Response::{$factory}()");
        }
    }

    public function testFactoriesKeepAStringAsTheRawBody()
    {
        $response = Response::notFound('Resource not found');

        $this->assertEquals('Resource not found', $response->getBody());
        $this->assertNull($response->getHeader('content-type'));
    }

    public function testFactoriesAnswerAnyOtherValueAsJson()
    {
        $response = Response::created(['name' => 'screen', 'tags' => Bunch::wrap(['tv'])]);

        $this->assertEquals(StatusCode::CREATED, $response->getStatusCode());
        $this->assertEquals('application/json', $response->getHeader('content-type'));
        $this->assertEquals(['name' => 'screen', 'tags' => ['tv']], $response->getJSON());
    }

    public function testTextIsSentAsPlainText()
    {
        $response = Response::text('<b>not markup</b>', StatusCode::NOT_FOUND);

        $this->assertEquals(StatusCode::NOT_FOUND, $response->getStatusCode());
        $this->assertEquals('text/plain', $response->getHeader('content-type'));
        $this->assertEquals('<b>not markup</b>', $response->getBody());
    }

    public function testIsOkCoversTheWholeTwoHundredRange()
    {
        $this->assertTrue(Response::ok()->isOk());
        $this->assertTrue(Response::created()->isOk());
        $this->assertTrue(Response::noContent()->isOk());

        $this->assertFalse(Response::movedPermanently('/home')->isOk());
        $this->assertFalse(Response::notFound()->isOk());
        $this->assertFalse(Response::internalServerError()->isOk());
    }

    /** `found()`, `seeOther()` and `movedPermanently()` sent their target as the body, without a Location header. */
    public function testRedirectionsCarryTheirTargetInALocationHeader()
    {
        $redirections = [
            StatusCode::MOVED_PERMANENTLY => Response::movedPermanently('/login'),
            StatusCode::FOUND => Response::found('/login'),
            StatusCode::SEE_OTHER => Response::seeOther('/login'),
            StatusCode::TEMPORARY_REDIRECT => Response::temporaryRedirect('/login'),
            StatusCode::PERMANENT_REDIRECT => Response::permanentRedirect('/login'),
        ];

        foreach ($redirections as $statusCode => $response) {
            $this->assertEquals($statusCode, $response->getStatusCode());
            $this->assertEquals('/login', $response->getHeader('location'));
            $this->assertEquals('', $response->getBody());
        }
    }

    /** A date in a resource's array was encoded as {"date":...,"timezone_type":...}. */
    public function testADateIsAnsweredInAtomFormat()
    {
        $response = Response::json(['sent_at' => new \DateTimeImmutable('2026-11-27 14:30:00+01:00')]);

        $this->assertEquals('{"sent_at":"2026-11-27T14:30:00+01:00"}', $response->getBody());
    }

    public function testADateIsAnsweredInTheConfiguredFormat()
    {
        $response = (new Configuration(new DateTimeConfiguration('d/m/Y')))->asGlobalInstance(
            fn () => Response::json(['sent_at' => new \DateTime('2026-11-27 14:30:00')])
        );

        $this->assertEquals('{"sent_at":"27\/11\/2026"}', $response->getBody());
    }

    public function testJsonSetsItsContentType()
    {
        $response = Response::json(['name' => 'screen']);

        $this->assertEquals('application/json', $response->getHeader('content-type'));
        $this->assertEquals(['name' => 'screen'], $response->getJSON());
    }

    public function testHtmlSetsItsContentType()
    {
        $response = Response::html('<p>hello</p>');

        $this->assertEquals('text/html', $response->getHeader('content-type'));
        $this->assertEquals('<p>hello</p>', $response->getBody());
    }

    public function testHeadersAreCaseInsensitive()
    {
        $response = (new Response())->withHeaders(['X-Custom-Header' => 'value']);

        $this->assertEquals('value', $response->getHeader('x-custom-header'));
        $this->assertEquals('value', $response->getHeader('X-CUSTOM-HEADER'));
    }

    public function testClientCachingIsExpressedInSeconds()
    {
        $this->assertEquals('max-age=3600', (new Response())->withClientCaching(3600)->getHeader('cache-control'));
    }

    public function testCorsHeadersAnswerAnAllowedOrigin()
    {
        $configuration = new CORSConfiguration(['https://example.org'], 'Content-Type', true, 600);

        $response = (new Response())->withCORSHeaders($this->fromOrigin('https://example.org'), ['GET', 'POST'], $configuration);

        $this->assertEquals('https://example.org', $response->getHeader('access-control-allow-origin'));
        $this->assertEquals('GET, POST', $response->getHeader('access-control-allow-methods'));
        $this->assertEquals('Content-Type', $response->getHeader('access-control-allow-headers'));
        $this->assertEquals('true', $response->getHeader('access-control-allow-credentials'));
        $this->assertEquals('600', $response->getHeader('access-control-max-age'));
        $this->assertEquals('Origin', $response->getHeader('vary'));
    }

    public function testCorsHeadersAreLeftOutForAnotherOrigin()
    {
        $configuration = new CORSConfiguration(['https://example.org'], allowCredentials: true);

        $response = (new Response())->withCORSHeaders($this->fromOrigin('https://evil.example.org'), configuration: $configuration);

        $this->assertNull($response->getHeader('access-control-allow-origin'));
        $this->assertNull($response->getHeader('access-control-allow-credentials'));
        $this->assertEquals('Origin', $response->getHeader('vary'));
    }

    public function testCorsHeadersAreLeftOutWithoutConfiguredOrigin()
    {
        $response = (new Response())->withCORSHeaders($this->fromOrigin('https://example.org'), configuration: new CORSConfiguration());

        $this->assertNull($response->getHeader('access-control-allow-origin'));
        $this->assertNull($response->getHeader('vary'));
    }

    /** Browsers refuse `*` with credentials : asking for both answers the wildcard alone. */
    public function testAWildcardOriginNeverAllowsCredentials()
    {
        $configuration = new CORSConfiguration(['*'], allowCredentials: true);

        $response = (new Response())->withCORSHeaders($this->fromOrigin('https://example.org'), configuration: $configuration);

        $this->assertEquals('*', $response->getHeader('access-control-allow-origin'));
        $this->assertNull($response->getHeader('access-control-allow-credentials'));
        $this->assertEquals('*', $response->getHeader('access-control-allow-methods'));
    }

    protected function fromOrigin(string $origin): Request
    {
        return new Request('GET', '/', headers: ['Origin' => $origin]);
    }

    /** Vary was overwritten : a cache keyed on Accept-Encoding or Accept served one variant to every client. */
    public function testCorsKeepsTheVaryHeaderAlreadySet()
    {
        $response = (new Response())
            ->withHeaders(['Vary' => 'Accept-Encoding'])
            ->withCORSHeaders($this->fromOrigin('https://example.org'), configuration: new CORSConfiguration(['https://example.org']))
        ;

        $this->assertEquals('Accept-Encoding, Origin', $response->getHeader('Vary'));
    }

    /** A process environment variable keeps "false" as written, which a cast to bool turned into true. */
    public function testCredentialsReadFromTheEnvironmentAreParsedAsABoolean()
    {
        $environment = new Environment(null);
        $environment->set('CORS_ALLOWED_CREDENTIALS', 'false');

        $configuration = Environment::withInstance($environment, fn () => new CORSConfiguration(['https://example.org']));

        $this->assertFalse($configuration->allowCredentials);
    }

    public function testJsonAnswersACollectionAsAList()
    {
        $this->assertEquals([1, 2, 3], Response::json(Bunch::wrap([1, 2, 3]))->getJSON());
        $this->assertEquals(['totals' => [1, 2]], Response::json(['totals' => Bunch::wrap([1, 2])])->getJSON());
    }

    public function testFileAnswersTheFileContent()
    {
        $this->storage->write('report.txt', 'yearly report');

        $response = Response::file($this->storage->path('report.txt'));

        $this->assertEquals(StatusCode::OK, $response->getStatusCode());
        $this->assertEquals('yearly report', $response->getBody());
        $this->assertEquals('text/plain', $response->getHeader('content-type'));
    }

    /** getJSON() used to decode the raw body, which stays empty for a response displayed through a callback */
    public function testFileContentCanBeReadAsJson()
    {
        $this->storage->write('document.json', json_encode(['Hello' => 'Goodbye']));

        $response = Response::file($this->storage->path('document.json'));

        $this->assertEquals(['Hello' => 'Goodbye'], $response->getJSON());
    }

    /** Without nosniff, a browser could guess HTML out of an uploaded file served as something else. */
    public function testAFileForbidsContentSniffing()
    {
        $this->storage->write('avatar.png', '<script>alert(1)</script>');

        $this->assertEquals('nosniff', Response::file($this->storage->path('avatar.png'))->getHeader('x-content-type-options'));
    }

    public function testDownloadAsksTheBrowserToSaveTheFile()
    {
        $this->storage->write('report.txt', 'yearly report');

        $response = Response::download($this->storage->path('report.txt'));

        $this->assertEquals('application/octet-stream', $response->getHeader('content-type'));
        $this->assertEquals("attachment; filename=\"report.txt\"; filename*=UTF-8''report.txt", $response->getHeader('content-disposition'));
        $this->assertEquals('yearly report', $response->getBody());
    }

    /** The name was written unquoted : a `;` or a `"` in it broke the header or added parameters of its own. */
    public function testADownloadNameIsQuotedAndEncoded()
    {
        $this->storage->write('report.txt', 'yearly report');

        $response = Response::file($this->storage->path('report.txt'), attachmentFile: 'année "2025"; x=1.txt');

        $this->assertEquals(
            "attachment; filename=\"ann__e _2025_; x=1.txt\"; filename*=UTF-8''ann%C3%A9e%20%222025%22%3B%20x%3D1.txt",
            $response->getHeader('content-disposition')
        );
    }

    public function testAResponseCallbackReplacesTheBody()
    {
        $response = (new Response(StatusCode::OK, 'ignored'))
            ->withResponseCallback(function () { echo 'from the callback'; })
        ;

        $this->assertEquals('from the callback', $response->getBody());
    }

    public function testToPsrResponseCarriesStatusHeadersAndBody()
    {
        $psrResponse = Response::json(['name' => 'screen'], StatusCode::CREATED)->toPsrResponse();

        $this->assertEquals(StatusCode::CREATED, $psrResponse->getStatusCode());
        $this->assertEquals('application/json', $psrResponse->getHeaderLine('content-type'));
        $this->assertEquals('{"name":"screen"}', (string) $psrResponse->getBody());
    }

    public function testFromPsrResponseCarriesStatusHeadersAndBody()
    {
        $response = Response::fromPsrResponse(new ReactResponse(StatusCode::CREATED, ['Content-Type' => 'application/json', 'Vary' => ['Origin', 'Accept']], '{"name":"screen"}'));

        $this->assertEquals(StatusCode::CREATED, $response->getStatusCode());
        $this->assertEquals('application/json', $response->getHeader('content-type'));
        $this->assertEquals('Origin, Accept', $response->getHeader('vary'));
        $this->assertEquals(['name' => 'screen'], $response->getJSON());
    }

    public function testToPsrResponseKeepsExplicitCorsHeaders()
    {
        $psrResponse = Response::ok()
            ->withCORSHeaders($this->fromOrigin('https://example.org'), ['GET'], new CORSConfiguration(['https://example.org']))
            ->toPsrResponse()
        ;

        $this->assertEquals('GET', $psrResponse->getHeaderLine('access-control-allow-methods'));
    }

    public function testToPsrResponseRendersTheResponseCallback()
    {
        $psrResponse = (new Response(StatusCode::OK))
            ->withResponseCallback(function () { echo 'from the callback'; })
            ->toPsrResponse()
        ;

        $this->assertEquals('from the callback', (string) $psrResponse->getBody());
    }

    public function testFromThrowableAnswersAnInternalServerError()
    {
        $response = Response::fromThrowable(new \RuntimeException('boom'));

        $this->assertEquals(StatusCode::INTERNAL_SERVER_ERROR, $response->getStatusCode());
        $this->assertStringStartsWith('Internal Server Error', $response->getBody());
    }

    /**
     * `server/Public/index.php` closes every request with `$response->logSelf()` : losing the
     * method turns each one into a 500, and only a test going through a real entry point
     * noticed the last time.
     */
    public function testAResponseCanLogItself()
    {
        $logger = new SpyLogger();

        $response = Response::json(['name' => 'screen']);

        $this->assertSame($response, $response->logSelf($logger));

        $this->assertEquals(['info'], $logger->levels());
        $this->assertEquals('{code} {content-type}', $logger->records[0][1]);
    }

    public function testDisplayEchoesTheBodyAndGivesTheResponseBack()
    {
        $response = Response::text('Hello');

        ob_start();
        $returned = $response->display(false);
        $output = ob_get_clean();

        $this->assertSame($response, $returned);
        $this->assertEquals('Hello', $output);
    }

    public function testDisplayingResponseListenersReceiveTheResponse()
    {
        $response = Response::text('Hello');
        $received = null;

        $events = new Events();
        $events->on(DisplayingResponse::class, function (DisplayingResponse $event) use (&$received) {
            $received = $event->response;
        });

        ob_start();
        Events::withInstance($events, fn () => $response->display(false));
        ob_end_clean();

        $this->assertSame($response, $received);
    }

    public function testPreventingDisplayingResponseSkipsTheDisplay()
    {
        $response = Response::text('Hello');

        $events = new Events();
        $events->on(DisplayingResponse::class, fn (DisplayingResponse $event) => $event->prevent());

        ob_start();
        $returned = Events::withInstance($events, fn () => $response->display(false));
        $output = ob_get_clean();

        $this->assertSame($response, $returned);
        $this->assertEquals('', $output);
    }

    public function testToObjectRefusesAFailedResponse()
    {
        $this->expectException(\RuntimeException::class);

        Response::notFound('{}')->toObject(Storage::class);
    }
}
