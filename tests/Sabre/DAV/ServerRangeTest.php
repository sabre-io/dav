<?php

declare(strict_types=1);

namespace Sabre\DAV;

use Sabre\HTTP;

/**
 * This file tests HTTP requests that use the Range: header.
 *
 * @copyright Copyright (C) fruux GmbH. (https://fruux.com/)
 * @author Evert Pot (http://evertpot.com/)
 * @license http://sabre.io/license/ Modified BSD License
 */
class ServerRangeTest extends \Sabre\AbstractDAVServerTestCase
{
    protected $setupFiles = true;

    /**
     * We need this string a lot.
     */
    protected $lastModified;

    public function setup(): void
    {
        parent::setUp();
        $this->server->createFile('files/test.txt', 'Test contents');

        $this->lastModified = HTTP\toDate(
            new \DateTime('@'.$this->server->tree->getNodeForPath('files/test.txt')->getLastModified())
        );

        $stream = popen('echo "Test contents"', 'r');
        $streamingFile = new Mock\StreamingFile(
            'no-seeking.txt',
            $stream
        );
        $streamingFile->setSize(12);
        $this->server->tree->getNodeForPath('files')->addNode($streamingFile);
    }

    public function testRange()
    {
        $request = new HTTP\Request('GET', '/files/test.txt', ['Range' => 'bytes=2-5']);
        $response = $this->request($request);

        self::assertEquals([
            'X-Sabre-Version' => [Version::VERSION],
            'Content-Type' => ['application/octet-stream'],
            'Content-Length' => [4],
            'Content-Range' => ['bytes 2-5/13'],
            'ETag' => ['"'.md5('Test contents').'"'],
            'Last-Modified' => [$this->lastModified],
        ],
            $response->getHeaders()
        );
        self::assertEquals(206, $response->getStatus());
        self::assertEquals('st c', $response->getBodyAsString());
    }

    /**
     * @depends testRange
     */
    public function testHeadRange()
    {
        $request = new HTTP\Request('HEAD', '/files/test.txt', ['Range' => 'bytes=2-']);
        $response = $this->request($request);

        self::assertEquals([
            'X-Sabre-Version' => [Version::VERSION],
            'Content-Type' => ['application/octet-stream'],
            'Content-Length' => [13],
            'ETag' => ['"'.md5('Test contents').'"'],
            'Last-Modified' => [$this->lastModified],
        ],
            $response->getHeaders()
        );

        self::assertEquals('', $response->getBodyAsString());
        self::assertEquals(200, $response->getStatus());
    }

    /**
     * @depends testRange
     */
    public function testStartRange()
    {
        $request = new HTTP\Request('GET', '/files/test.txt', ['Range' => 'bytes=2-']);
        $response = $this->request($request);

        self::assertEquals([
            'X-Sabre-Version' => [Version::VERSION],
            'Content-Type' => ['application/octet-stream'],
            'Content-Length' => [11],
            'Content-Range' => ['bytes 2-12/13'],
            'ETag' => ['"'.md5('Test contents').'"'],
            'Last-Modified' => [$this->lastModified],
        ],
            $response->getHeaders()
        );

        self::assertEquals(206, $response->getStatus());
        self::assertEquals('st contents', $response->getBodyAsString());
    }

    /**
     * @depends testRange
     */
    public function testEndRange()
    {
        $request = new HTTP\Request('GET', '/files/test.txt', ['Range' => 'bytes=-8']);
        $response = $this->request($request);

        self::assertEquals([
            'X-Sabre-Version' => [Version::VERSION],
            'Content-Type' => ['application/octet-stream'],
            'Content-Length' => [8],
            'Content-Range' => ['bytes 5-12/13'],
            'ETag' => ['"'.md5('Test contents').'"'],
            'Last-Modified' => [$this->lastModified],
        ],
            $response->getHeaders()
        );

        self::assertEquals(206, $response->getStatus());
        self::assertEquals('contents', $response->getBodyAsString());
    }

    /**
     * @depends testRange
     */
    public function testTooHighRange()
    {
        $request = new HTTP\Request('GET', '/files/test.txt', ['Range' => 'bytes=100-200']);
        $response = $this->request($request);

        self::assertEquals(416, $response->getStatus());
    }

    /**
     * @depends testRange
     */
    public function testCrazyRange()
    {
        $request = new HTTP\Request('GET', '/files/test.txt', ['Range' => 'bytes=8-4']);
        $response = $this->request($request);

        self::assertEquals(416, $response->getStatus());
    }

    public function testNonSeekableStream()
    {
        $request = new HTTP\Request('GET', '/files/no-seeking.txt', ['Range' => 'bytes=2-5']);
        $response = $this->request($request);

        self::assertEquals(206, $response->getStatus());
        self::assertEquals([
            'X-Sabre-Version' => [Version::VERSION],
            'Content-Type' => ['application/octet-stream'],
            'Content-Length' => [4],
            'Content-Range' => ['bytes 2-5/12'],
            // 'ETag'            => ['"' . md5('Test contents') . '"'],
            'Last-Modified' => [$this->lastModified],
        ],
            $response->getHeaders()
        );

        self::assertEquals('st c', $response->getBodyAsString());
    }

    /**
     * @depends testRange
     */
    public function testIfRangeEtag()
    {
        $request = new HTTP\Request('GET', '/files/test.txt', [
            'Range' => 'bytes=2-5',
            'If-Range' => '"'.md5('Test contents').'"',
        ]);
        $response = $this->request($request);

        self::assertEquals([
            'X-Sabre-Version' => [Version::VERSION],
            'Content-Type' => ['application/octet-stream'],
            'Content-Length' => [4],
            'Content-Range' => ['bytes 2-5/13'],
            'ETag' => ['"'.md5('Test contents').'"'],
            'Last-Modified' => [$this->lastModified],
        ],
            $response->getHeaders()
        );

        self::assertEquals(206, $response->getStatus());
        self::assertEquals('st c', $response->getBodyAsString());
    }

    /**
     * @depends testIfRangeEtag
     */
    public function testIfRangeEtagIncorrect()
    {
        $request = new HTTP\Request('GET', '/files/test.txt', [
            'Range' => 'bytes=2-5',
            'If-Range' => '"foobar"',
        ]);
        $response = $this->request($request);

        self::assertEquals([
            'X-Sabre-Version' => [Version::VERSION],
            'Content-Type' => ['application/octet-stream'],
            'Content-Length' => [13],
            'ETag' => ['"'.md5('Test contents').'"'],
            'Last-Modified' => [$this->lastModified],
        ],
            $response->getHeaders()
        );

        self::assertEquals(200, $response->getStatus());
        self::assertEquals('Test contents', $response->getBodyAsString());
    }

    /**
     * @depends testIfRangeEtag
     */
    public function testIfRangeModificationDate()
    {
        $request = new HTTP\Request('GET', '/files/test.txt', [
            'Range' => 'bytes=2-5',
            'If-Range' => 'tomorrow',
        ]);
        $response = $this->request($request);

        self::assertEquals([
            'X-Sabre-Version' => [Version::VERSION],
            'Content-Type' => ['application/octet-stream'],
            'Content-Length' => [4],
            'Content-Range' => ['bytes 2-5/13'],
            'ETag' => ['"'.md5('Test contents').'"'],
            'Last-Modified' => [$this->lastModified],
        ],
            $response->getHeaders()
        );

        self::assertEquals(206, $response->getStatus());
        self::assertEquals('st c', $response->getBodyAsString());
    }

    /**
     * @depends testIfRangeModificationDate
     */
    public function testIfRangeModificationDateModified()
    {
        $request = new HTTP\Request('GET', '/files/test.txt', [
            'Range' => 'bytes=2-5',
            'If-Range' => '-2 years',
        ]);
        $response = $this->request($request);

        self::assertEquals([
            'X-Sabre-Version' => [Version::VERSION],
            'Content-Type' => ['application/octet-stream'],
            'Content-Length' => [13],
            'ETag' => ['"'.md5('Test contents').'"'],
            'Last-Modified' => [$this->lastModified],
        ],
            $response->getHeaders()
        );

        self::assertEquals(200, $response->getStatus());
        self::assertEquals('Test contents', $response->getBodyAsString());
    }

    public function testGetHttpRangeLargeOffsets()
    {
        $this->server->httpRequest = new HTTP\Request('GET', '/files/test.txt', ['Range' => 'bytes=2147483648-2147484671']);
        $range = $this->server->getHTTPRange();

        // On 32-bit PHP offsets beyond PHP_INT_MAX must come back as float,
        // on 64-bit PHP they fit into int.
        $expected = [
            2147483648 > PHP_INT_MAX ? (float) 2147483648 : 2147483648,
            2147484671 > PHP_INT_MAX ? (float) 2147484671 : 2147484671,
        ];
        self::assertSame($expected, $range);
    }

    public function testGetHttpRangeSuffixLargeOffsets()
    {
        $this->server->httpRequest = new HTTP\Request('GET', '/files/test.txt', ['Range' => 'bytes=-1000']);
        self::assertSame([null, 1000], $this->server->getHTTPRange());
    }

    public function testTooHighRangeBeyondTwoGiB()
    {
        $fd = $this->addLargeStreamFile();
        $request = new HTTP\Request('GET', '/files/past-2gib.bin', ['Range' => 'bytes=2147483664-']);
        $response = $this->request($request);

        self::assertEquals(416, $response->getStatus());
        $this->closeLargeStreamFile($fd);
    }

    /**
     * A suffix range of a stream larger than 2 GiB. On 32-bit PHP the start
     * offset is beyond PHP_INT_MAX (and lands there as float), so the code
     * must seek to PHP_INT_MAX and read-discard the remaining bytes instead
     * of passing a float to fseek().
     */
    public function testSuffixRangeBeyondTwoGiB()
    {
        $fd = $this->addLargeStreamFile();
        $request = new HTTP\Request('GET', '/files/past-2gib.bin', ['Range' => 'bytes=-16']);
        $response = $this->request($request);

        self::assertEquals(206, $response->getStatus());
        self::assertEquals('bytes 2147483648-2147483663/2147483664', $response->getHeader('Content-Range'));
        self::assertEquals('16', (string) $response->getHeader('Content-Length'));
        self::assertEquals('PAST2GIB_MARKER!', $response->getBodyAsString());
        $this->closeLargeStreamFile($fd);
    }

    /**
     * A start range beyond the 2 GiB boundary. On 32-bit PHP the offset used
     * to saturate at PHP_INT_MAX, producing a wrong Content-Range and body
     * position.
     */
    public function testStartRangeBeyondTwoGiB()
    {
        $fd = $this->addLargeStreamFile();
        $request = new HTTP\Request('GET', '/files/past-2gib.bin', ['Range' => 'bytes=2147483648-']);
        $response = $this->request($request);

        self::assertEquals(206, $response->getStatus());
        self::assertEquals('bytes 2147483648-2147483663/2147483664', $response->getHeader('Content-Range'));
        $body = $response->getBody();
        self::assertTrue(is_resource($body));
        // The requested bytes: the marker written right past PHP_INT_MAX.
        self::assertEquals('PAST2GIB_MARKER!', fread($body, 16));
        $this->closeLargeStreamFile($fd);
    }

    /**
     * An empty read before feof signals a broken stream. The old code kept
     * reading forever (or, once the stream finally signalled EOF, claimed an
     * unsatisfiable range); now the request fails with 500 instead.
     */
    public function testEmptyReadBeforeEofFailsRequest()
    {
        stream_wrapper_register('sabre-broken-stream', BrokenStreamWrapper::class);
        try {
            $fd = fopen('sabre-broken-stream://test', 'rb');
            $streamingFile = new Mock\StreamingFile('broken-stream.bin', $fd);
            $streamingFile->setSize(13);
            $this->server->tree->getNodeForPath('files')->addNode($streamingFile);

            $request = new HTTP\Request('GET', '/files/broken-stream.bin', ['Range' => 'bytes=2-5']);
            $response = $this->request($request);

            self::assertEquals(500, $response->getStatus());
            self::assertStringContainsString('Reading the entity stream failed', $response->getBodyAsString());
        } finally {
            stream_wrapper_unregister('sabre-broken-stream');
        }
    }

    /**
     * Adds a mock file of 2 147 483 664 bytes (2^31 + marker length) as a
     * sparse temporary file and returns its stream. One byte is written at
     * the last addressable 32-bit offset (min(PHP_INT_MAX, 2^31 - 1)), the
     * marker right after it: the marker then sits past the 32-bit int
     * boundary, so suffix and start ranges must cross it. Every seek stays
     * within that boundary, which even an unpatched 32-bit PHP performs. A
     * failed seek or write, or a marker that does not read back from its
     * exact offset, aborts with the fixture cleaned up instead of
     * producing a bogus large-file test.
     */
    protected function addLargeStreamFile()
    {
        $marker = 'PAST2GIB_MARKER!';
        $boundary = min(PHP_INT_MAX, 2147483647);
        $size = $boundary + 1 + strlen($marker); // a float literal on 32-bit PHP
        $path = tempnam(sys_get_temp_dir(), 'sabre-dav-2gib-');
        $fd = fopen($path, 'w+b');
        try {
            if (!is_resource($fd)) {
                throw new \RuntimeException('Failed to open the sparse fixture '.$path);
            }
            if (0 !== fseek($fd, $boundary)
                || 1 !== fwrite($fd, 'X')
                || strlen($marker) !== fwrite($fd, $marker)) {
                throw new \RuntimeException('Failed to write the fixture marker at the 2 GiB boundary');
            }
            fseek($fd, $boundary);
            if ('X'.$marker !== fread($fd, 1 + strlen($marker))) {
                throw new \RuntimeException('The fixture marker did not read back from its exact offset');
            }
            rewind($fd);

            $streamingFile = new Mock\StreamingFile('past-2gib.bin', $fd);
            $streamingFile->setSize($size);
            $this->server->tree->getNodeForPath('files')->addNode($streamingFile);

            return $fd;
        } catch (\RuntimeException $e) {
            if (is_resource($fd)) {
                fclose($fd);
            }
            @unlink($path);
            throw $e;
        }
    }

    /**
     * Cleans up the sparse temporary file behind the large mock stream.
     */
    protected function closeLargeStreamFile($fd)
    {
        if (is_resource($fd)) {
            $uri = stream_get_meta_data($fd)['uri'];
            fclose($fd);
            @unlink($uri);
        }
    }
}

/**
 * A stream that always reports "no data right now" (empty read, no EOF):
 * the classic signature of a broken or stuck stream source.
 */
class BrokenStreamWrapper
{
    public $context;

    private $reads = 0;

    public function stream_open($path, $mode, $options, &$opened_path)
    {
        return true;
    }

    public function stream_read($count)
    {
        return '';
    }

    public function stream_eof()
    {
        // Cap the empty reads so a run against the unfixed code terminates
        // with a 416 instead of looping forever.
        return ++$this->reads > 8;
    }

    public function stream_seek($offset, $whence)
    {
        // Failing fseek (without a warning) routes the request through the
        // read-discard fallback, where the broken stream is detected.
        return false;
    }
}
