<?php

namespace Cube\Tests\Units\Web;

use Cube\Data\Database\Database;
use Cube\Tests\Units\Database\TestMultipleDrivers;
use Cube\Tests\Units\Env\Classes\SpyLogger;
use Cube\Tests\Units\Models\Module;
use Cube\Tests\Units\Web\Examples\PriceRequest;
use Cube\Web\Http\Request;
use Cube\Web\Http\Response;
use Cube\Web\Http\Rules\Param;
use Cube\Web\Http\Rules\Rule;
use Cube\Web\Http\Rules\UploadRule;
use Cube\Web\Http\Upload;
use Cube\Web\Router\Route;
use Cube\Web\Router\Router;
use Cube\Web\Router\RouterConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use React\Http\Io\BufferedBody;
use React\Http\Io\UploadedFile;
use React\Http\Message\ServerRequest;

/**
 * @internal
 */
class RequestTest extends TestCase
{
    use TestMultipleDrivers;

    public static function fakeCallback(Request $request, Module $module)
    {
        /** @var Module $module */
        $module = $request->getSlugObject('module');

        return Response::json($module->label);
    }

    public function testOnlyAJsonMediaTypeIsReadAsJson()
    {
        $this->assertTrue(Request::isJSONContentType('application/json'));
        $this->assertTrue(Request::isJSONContentType('Application/JSON; charset=utf-8'));
        $this->assertTrue(Request::isJSONContentType('application/problem+json'));
        $this->assertFalse(Request::isJSONContentType('text/plain; x=application/json'));
        $this->assertFalse(Request::isJSONContentType('text/html+json'));
        $this->assertFalse(Request::isJSONContentType(''));
    }

    public function testOnlyReturnsSpecifiedKeys()
    {
        $request = new Request('POST', '/', [], ['name' => 'screen', 'price_dollar' => 10, 'extra' => 'ignored']);

        $result = $request->only(['name', 'price_dollar']);

        $this->assertEquals(['name' => 'screen', 'price_dollar' => 10], $result);
        $this->assertArrayNotHasKey('extra', $result);
    }

    public function testOnlySilentlyIgnoresMissingKeys()
    {
        $request = new Request('POST', '/', [], ['name' => 'screen']);

        $result = $request->only(['name', 'price_dollar']);

        $this->assertEquals(['name' => 'screen'], $result);
        $this->assertArrayNotHasKey('price_dollar', $result);
    }

    public function testOnlyWithValidated()
    {
        $baseRequest = new Request('GET', '/', ['price' => '50'], []);
        $request = PriceRequest::fromRequest($baseRequest); // validated() will parse the price to int

        $unvalidatedOnly = $request->only(['price'], false);
        $validatedOnly = $request->only(['price'], true);

        $this->assertTrue('50' === $unvalidatedOnly['price']);
        $this->assertTrue(50 === $validatedOnly['price']);
    }

    public function testParamReadsGetThenPost()
    {
        $request = new Request('POST', '/', ['page' => '2'], ['page' => '9', 'name' => 'screen']);

        $this->assertEquals('2', $request->param('page'));
        $this->assertEquals('screen', $request->param('name'));
        $this->assertNull($request->param('unknown'));
        $this->assertEquals('fallback', $request->param('unknown', 'fallback'));
    }

    /**
     * param() used to look into the raw body first, and a body is a string : asking for "0"
     * answered its first byte instead of the parameter of that name.
     */
    public function testParamDoesNotReadIntoTheRawBody()
    {
        $request = new Request('POST', '/', [], ['0' => 'the real value'], [], [], 'abcdef');

        $this->assertEquals('the real value', $request->param('0'));
    }

    public function testAJsonBodyIsDecodedIntoPost()
    {
        $request = new Request(
            'POST',
            '/',
            [],
            [],
            ['content-type' => 'application/json'],
            [],
            json_encode(['name' => 'screen', 'price' => 10])
        );

        $this->assertEquals(['name' => 'screen', 'price' => 10], $request->post());
        $this->assertEquals('screen', $request->param('name'));
    }

    /**
     * A malformed body is something a client got wrong, not something the framework should
     * blow up on : the request stays usable and the rules answer for it.
     */
    public function testAMalformedJsonBodyLeavesTheRequestUsable()
    {
        $request = new Request('POST', '/', [], [], ['content-type' => 'application/json'], [], '{not json');

        $this->assertEquals([], $request->post());
        $this->assertEquals('{not json', $request->getBody());
    }

    public function testARequestCanLogItselfAndGivesItselfBack()
    {
        $logger = new SpyLogger();
        $request = new Request('GET', '/product');

        $this->assertSame($request, $request->logSelf($logger));
        $this->assertEquals(['info'], $logger->levels());
        $this->assertEquals('{method} {path}', $logger->records[0][1]);
    }

    public function testQueryStringIsStrippedFromThePath()
    {
        $this->assertEquals('/products', (new Request('GET', '/products?page=2'))->getPath());
    }

    /** The query of a path was dropped : `$client->get('/products?page=2')` asked for the first page. */
    public function testTheQueryStringOfAPathIsKeptAsGetParameters()
    {
        $request = new Request('GET', '/products?page=2&sort=name', ['sort' => 'price']);

        $this->assertEquals(['sort' => 'price', 'page' => '2'], $request->get());
    }

    /** fromGlobals() trimmed the trailing slash before stripping the query, so `/products/?page=2` kept it. */
    public function testATrailingSlashBeforeTheQueryStringIsTrimmed()
    {
        $originalUri = $_SERVER['REQUEST_URI'] ?? null;
        $_SERVER['REQUEST_URI'] = '/products/?page=2';

        try {
            $this->assertEquals('/products', Request::fromGlobals()->getPath());
        } finally {
            $_SERVER['REQUEST_URI'] = $originalUri;
        }
    }

    public function testAnEmptyQueryStringIsNotPartOfThePath()
    {
        $this->assertEquals('/products', (new Request('GET', '/products?'))->getPath());
    }

    public function testTheConstructorTrimsTheTrailingSlash()
    {
        $this->assertEquals('/products', (new Request('GET', '/products/'))->getPath());
        $this->assertEquals('/', (new Request('GET', '/'))->getPath());
    }

    public function testTheConstructorNormalizesScalarStrings()
    {
        $request = new Request('POST', '/', ['archived' => 'false', 'deleted' => 'null'], ['visible' => 'on']);

        $this->assertSame(['archived' => false, 'deleted' => null], $request->get());
        $this->assertSame(['visible' => true], $request->post());
    }

    public function testAJsonBodyKeepsItsOwnTypes()
    {
        $request = new Request('POST', '/', [], [], ['Content-Type' => 'application/json'], [], '{"status":"off"}');

        $this->assertSame(['status' => 'off'], $request->post());
    }

    public function testAllMergesGetAndPost()
    {
        $request = new Request('POST', '/', ['shared' => 'from get'], ['shared' => 'from post', 'only' => 'post']);

        $this->assertEquals(['shared' => 'from get', 'only' => 'post'], $request->all());
        $this->assertEquals(['shared' => 'from post', 'only' => 'post'], $request->all(false));
    }

    public function testFromRequestKeepsTheSubclass()
    {
        $request = PriceRequest::fromRequest(new Request('GET', '/', ['price' => '50']));

        $this->assertInstanceOf(PriceRequest::class, $request);
        $this->assertEquals('50', $request->param('price'));
    }

    public function testFromRequestCarriesEveryPart()
    {
        $source = new Request('POST', '/products', ['page' => '2'], ['name' => 'screen'], ['x-token' => 'abc'], [], 'body', '127.0.0.1', ['session' => 'xyz']);

        $copy = Request::fromRequest($source);

        $this->assertEquals('POST', $copy->getMethod());
        $this->assertEquals('/products', $copy->getPath());
        $this->assertEquals(['page' => '2'], $copy->get());
        $this->assertEquals(['name' => 'screen'], $copy->post());
        $this->assertEquals('abc', $copy->getHeader('x-token'));
        $this->assertEquals('body', $copy->getBody());
        $this->assertEquals('127.0.0.1', $copy->getIp());
        $this->assertEquals(['session' => 'xyz'], $copy->getCookies());
    }

    public function testFromPsrRequestCarriesEveryPart()
    {
        $psrRequest = (new ServerRequest('POST', 'http://localhost/products?page=2', ['X-Token' => 'abc'], 'body', '1.1', ['REMOTE_ADDR' => '127.0.0.1']))
            ->withParsedBody(['name' => 'screen'])
            ->withCookieParams(['session' => 'xyz'])
        ;

        $request = Request::fromPsrRequest($psrRequest);

        $this->assertEquals('POST', $request->getMethod());
        $this->assertEquals('/products', $request->getPath());
        $this->assertEquals(['page' => '2'], $request->get());
        $this->assertEquals(['name' => 'screen'], $request->post());
        $this->assertEquals('abc', $request->getHeader('x-token'));
        $this->assertEquals('body', $request->getBody());
        $this->assertEquals('127.0.0.1', $request->getIp());
        $this->assertEquals(['session' => 'xyz'], $request->getCookies());
    }

    public function testToPsrRequestCarriesEveryPart()
    {
        $request = new Request('POST', '/products?page=2', [], ['name' => 'screen'], ['X-Token' => 'abc'], [], 'body', '127.0.0.1', ['session' => 'xyz']);

        $psrRequest = $request->toPsrRequest();

        $this->assertEquals('POST', $psrRequest->getMethod());
        $this->assertEquals('/products', $psrRequest->getUri()->getPath());
        $this->assertEquals('page=2', $psrRequest->getUri()->getQuery());
        $this->assertEquals(['page' => '2'], $psrRequest->getQueryParams());
        $this->assertEquals(['name' => 'screen'], $psrRequest->getParsedBody());
        $this->assertEquals('abc', $psrRequest->getHeaderLine('X-Token'));
        $this->assertEquals('body', (string) $psrRequest->getBody());
        $this->assertEquals('127.0.0.1', $psrRequest->getServerParams()['REMOTE_ADDR']);
        $this->assertEquals(['session' => 'xyz'], $psrRequest->getCookieParams());
    }

    public function testARequestSurvivesARoundTripThroughPsr()
    {
        $request = new Request('PUT', '/products/4', ['dry' => true], [], ['Content-Type' => 'application/json'], [], '{"name":"screen"}', '10.0.0.1', ['session' => 'xyz']);

        $roundTrip = Request::fromPsrRequest($request->toPsrRequest());

        $this->assertEquals($request->getMethod(), $roundTrip->getMethod());
        $this->assertEquals($request->getPath(), $roundTrip->getPath());
        $this->assertSame($request->get(), $roundTrip->get());
        $this->assertSame($request->post(), $roundTrip->post());
        $this->assertEquals($request->getHeaders(), $roundTrip->getHeaders());
        $this->assertEquals($request->getBody(), $roundTrip->getBody());
        $this->assertEquals($request->getIp(), $roundTrip->getIp());
        $this->assertEquals($request->getCookies(), $roundTrip->getCookies());
    }

    public function testFromPsrRequestKeepsTheSubclass()
    {
        $request = PriceRequest::fromPsrRequest(new ServerRequest('GET', 'http://localhost/?price=50'));

        $this->assertInstanceOf(PriceRequest::class, $request);
        $this->assertEquals('50', $request->param('price'));
    }

    public function testFromPsrRequestTrimsTheTrailingSlash()
    {
        $this->assertEquals('/products', Request::fromPsrRequest(new ServerRequest('GET', 'http://localhost/products/?page=2'))->getPath());
        $this->assertEquals('/', Request::fromPsrRequest(new ServerRequest('GET', 'http://localhost/'))->getPath());
    }

    public function testFromPsrRequestNormalizesScalarStrings()
    {
        $request = Request::fromPsrRequest(
            (new ServerRequest('POST', 'http://localhost/?archived=false&deleted=null'))
                ->withParsedBody(['visible' => 'on'])
        );

        $this->assertSame(['archived' => false, 'deleted' => null], $request->get());
        $this->assertSame(['visible' => true], $request->post());
    }

    public function testFromPsrRequestJoinsRepeatedHeaders()
    {
        $request = Request::fromPsrRequest(new ServerRequest('GET', 'http://localhost/', ['Accept' => ['text/html', 'application/json']]));

        $this->assertEquals('text/html, application/json', $request->getHeader('accept'));
    }

    public function testFromPsrRequestDecodesAJsonBody()
    {
        $request = Request::fromPsrRequest(new ServerRequest('POST', 'http://localhost/', ['Content-Type' => 'application/json'], '{"name":"screen"}'));

        $this->assertEquals(['name' => 'screen'], $request->post());
    }

    public function testARequestWithoutRemoteAddressHasNoIp()
    {
        $this->assertNull(Request::fromPsrRequest(new ServerRequest('GET', 'http://localhost/'))->getIp());
    }

    public function testFromPsrRequestWritesUploadsToTemporaryFiles()
    {
        $request = Request::fromPsrRequest(
            (new ServerRequest('POST', 'http://localhost/'))->withUploadedFiles([
                'invoice' => new UploadedFile(new BufferedBody('invoice content'), 15, UPLOAD_ERR_OK, 'invoice.pdf', 'application/pdf'),
                'photos' => [
                    new UploadedFile(new BufferedBody('first'), 5, UPLOAD_ERR_OK, 'first.png', 'image/png'),
                    new UploadedFile(new BufferedBody('second'), 6, UPLOAD_ERR_OK, 'second.png', 'image/png'),
                ],
            ])
        );

        try {
            $this->assertEquals('invoice content', file_get_contents($request->upload('invoice')->tempName));

            $this->assertEquals(['first', 'second'], array_map(
                fn (Upload $upload) => file_get_contents($upload->tempName),
                $request->uploads('photos')
            ));
        } finally {
            foreach ($request->getUploads() as $upload)
                unlink($upload->tempName);
        }
    }

    public function testValidatedAcceptsAnExplicitValidator()
    {
        $request = new Request('GET', '/', ['price' => '50', 'extra' => 'ignored']);

        $validated = $request->validated(validator: Param::object(['price' => Param::integer()]));

        $this->assertSame(['price' => 50], $validated);
    }

    public function testValidatedRefusesAKeyItDoesNotHold()
    {
        $this->expectException(\InvalidArgumentException::class);

        (new Request('GET', '/', ['price' => '50']))->validated('unknown', Param::object(['price' => Param::integer()]));
    }

    public function testValidatedAnswersNullForAMissingOptionalKey()
    {
        $validator = Param::object(['price' => Param::integer(), 'discount' => Param::integer()->optional()]);
        $request = new Request('GET', '/', ['price' => '50']);

        $this->assertSame(['price' => 50], $request->validated(validator: $validator));
        $this->assertNull($request->validated('discount', $validator));
    }

    public function testARequestWithoutRulesAcceptsAnything()
    {
        $request = new Request('GET', '/', ['anything' => 'goes']);

        $this->assertTrue($request->isValid());
        $this->assertEquals(['anything' => 'goes'], $request->validated());
    }

    public function testAnInvalidRequestReportsItsErrors()
    {
        $request = PriceRequest::fromRequest(new Request('GET', '/', ['price' => 'not a number']));

        $this->assertFalse($request->isValid());
        $this->assertArrayHasKey('price', $request->validate()->getErrors());
    }

    #[DataProvider('getDatabases')]
    public function testParametersBinding(Database $database)
    {
        Database::withInstance($database, function () {
            $router = new Router(new RouterConfiguration());
            $router->addRoutes(
                Route::get('/{module}', [self::class, 'fakeCallback'])
            );

            $response = $router->route(
                new Request('GET', '/1')
            );

            $this->assertEquals('product', $response->getJSON());
        });
    }

    /** Keyed inputs (photos[front]) were read by position, and nested ones (files[a][b]) raised warnings. */
    public function testUploadsFromKeyedAndNestedInputs()
    {
        $files = $_FILES;
        try {
            // What PHP builds for <input name="photos[front]"> + <input name="photos[back]"> + <input name="nested[a][b]">
            $_FILES = [
                'photos' => [
                    'name' => ['front' => 'front.png', 'back' => 'back.png'],
                    'type' => ['front' => 'image/png', 'back' => 'image/png'],
                    'tmp_name' => ['front' => '/tmp/front', 'back' => '/tmp/back'],
                    'error' => ['front' => UPLOAD_ERR_OK, 'back' => UPLOAD_ERR_OK],
                    'size' => ['front' => 1, 'back' => 1],
                ],
                'nested' => [
                    'name' => ['a' => ['b' => 'deep.png']],
                    'type' => ['a' => ['b' => 'image/png']],
                    'tmp_name' => ['a' => ['b' => '/tmp/deep']],
                    'error' => ['a' => ['b' => UPLOAD_ERR_OK]],
                    'size' => ['a' => ['b' => 1]],
                ],
            ];

            $uploads = Request::fromGlobals()->getUploads();
        } finally {
            $_FILES = $files;
        }

        $this->assertEquals(['front.png', 'back.png'], array_map(fn (Upload $upload) => $upload->filename, $uploads));
    }

    /** `UploadRule::new(nullable: true)` still answered "avatar is required" when the file was left out. */
    public function testANullableUploadMayBeLeftOut()
    {
        $request = self::requestWithRules(['avatar' => UploadRule::new(nullable: true)]);

        $this->assertTrue($request->isValid());
        $this->assertNull($request->validated('avatar'));
    }

    /** An empty file input still reaches PHP as an UPLOAD_ERR_NO_FILE entry, which a nullable rule refused as a failed upload. */
    public function testAnEmptyFileInputIsNoUpload()
    {
        $files = $_FILES;
        try {
            $_FILES = [
                'avatar' => ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0],
            ];

            $uploads = Request::fromGlobals()->getUploads();
        } finally {
            $_FILES = $files;
        }

        $this->assertSame([], $uploads);
    }

    /** One file under a field reached the rules as a single Upload, several as a list : a list rule failed with one file. */
    public function testUploadsReachTheirRuleInTheShapeItDeclares()
    {
        $rules = ['photos' => Param::array(UploadRule::new()), 'avatar' => UploadRule::new()];

        $oneFile = self::requestWithRules($rules, [self::newUpload('photos'), self::newUpload('avatar')]);
        $this->assertTrue($oneFile->isValid());
        $this->assertCount(1, $oneFile->validated('photos'));
        $this->assertInstanceOf(Upload::class, $oneFile->validated('avatar'));

        $severalFiles = self::requestWithRules($rules, [self::newUpload('photos'), self::newUpload('photos'), self::newUpload('avatar')]);
        $this->assertTrue($severalFiles->isValid());
        $this->assertCount(2, $severalFiles->validated('photos'));

        $severalAvatars = self::requestWithRules($rules, [self::newUpload('photos'), self::newUpload('avatar'), self::newUpload('avatar')]);
        $this->assertFalse($severalAvatars->isValid());
    }

    /**
     * @param array<string,Rule> $rules
     * @param Upload[]           $uploads
     */
    protected static function requestWithRules(array $rules, array $uploads = []): Request
    {
        $request = new class('POST', '/', uploads: $uploads) extends Request {
            public array $rules = [];

            public function getRules(): array
            {
                return $this->rules;
            }
        };
        $request->rules = $rules;

        return $request;
    }

    protected static function newUpload(string $inputName): Upload
    {
        return new Upload(['name' => 'photo.png', 'type' => 'image/png', 'tmp_name' => '/tmp/photo', 'error' => UPLOAD_ERR_OK, 'size' => 1], $inputName);
    }

    #[DataProvider('getForwardedRequests')]
    public function testTheClientAddressIsForwardedOnlyByTrustedProxies(?string $remoteAddress, ?string $forwardedFor, array $trustedProxies, ?string $clientAddress)
    {
        $request = new Request(headers: null === $forwardedFor ? [] : ['X-Forwarded-For' => $forwardedFor], ip: $remoteAddress);

        $this->assertSame($clientAddress, $request->getClientIp(new RouterConfiguration(trustedProxies: $trustedProxies)));
    }

    public static function getForwardedRequests(): array
    {
        return [
            'no proxy' => ['93.184.215.14', null, [], '93.184.215.14'],
            'header from an untrusted client' => ['93.184.215.14', '1.2.3.4', [], '93.184.215.14'],
            'trusted proxy' => ['10.0.0.5', '93.184.215.14', ['10.0.0.0/8'], '93.184.215.14'],
            'a forged entry before the real one' => ['10.0.0.5', '1.2.3.4, 93.184.215.14', ['10.0.0.0/8'], '93.184.215.14'],
            'chain of trusted proxies' => ['10.0.0.5', '93.184.215.14, 10.0.0.9', ['10.0.0.0/8'], '93.184.215.14'],
            'trusted proxy without header' => ['10.0.0.5', null, ['10.0.0.0/8'], '10.0.0.5'],
            'invalid entry' => ['10.0.0.5', '93.184.215.14, not-an-ip', ['10.0.0.0/8'], '10.0.0.5'],
            'IPv6 proxy' => ['fd00::1', '2606:2800:21f:cb07:6820:80da:af6b:8b2c', ['fd00::/8'], '2606:2800:21f:cb07:6820:80da:af6b:8b2c'],
            'no address' => [null, '93.184.215.14', ['10.0.0.0/8'], null],
        ];
    }

    public function testATrustedProxyMustBeAnAddressOrANetwork()
    {
        $this->expectExceptionMessage('Trusted proxy [proxy.internal]');

        new RouterConfiguration(trustedProxies: ['proxy.internal']);
    }
}
