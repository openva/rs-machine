<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RsMachine\DeadWebsites;

/**
 * Serves canned responses instead of going to the network.
 */
class DeadWebsitesStub extends DeadWebsites
{
    public int $rdapRequests = 0;

    /**
     * @param array<string, ?array{status: int, body: string}> $rdap  By domain.
     * @param array<string, ?array{url: string, body: string}>              $pages By URL.
     * @param list<string>                                                  $resolving Hosts with addresses.
     * @param list<string>                                                  $delegated Domains with nameservers.
     */
    public function __construct(
        private array $rdapResponses = [],
        private array $pages = [],
        private readonly array $resolving = [],
        private readonly array $delegated = [],
    ) {
    }

    protected function rdapRequest(string $domain): ?array
    {
        $this->rdapRequests++;
        return $this->rdapResponses[$domain] ?? null;
    }

    protected function fetchPage(string $url): ?array
    {
        return $this->pages[$url] ?? null;
    }

    protected function hasAddress(string $host): bool
    {
        return in_array($host, $this->resolving, true);
    }

    protected function hasNameservers(string $domain): bool
    {
        return in_array($domain, $this->delegated, true);
    }

    protected function pause(int $seconds): void
    {
    }
}

class DeadWebsitesTest extends TestCase
{
    private static function rdap(array $record): array
    {
        return ['status' => 200, 'body' => json_encode($record)];
    }

    private static function registered(string $expires = '2099-01-01T00:00:00Z', string $registered = '2010-01-01T00:00:00Z'): array
    {
        return self::rdap([
            'status' => ['client transfer prohibited'],
            'events' => [
                ['eventAction' => 'registration', 'eventDate' => $registered],
                ['eventAction' => 'expiration', 'eventDate' => $expires],
            ],
        ]);
    }

    public static function hosts(): array
    {
        return [
            'full URL'           => ['https://www.Example.com/about', 'www.example.com'],
            'without a scheme'   => ['example.com/', 'example.com'],
            'with spaces'        => [' http://example.org ', 'example.org'],
            'trailing dot'       => ['http://example.com./', 'example.com'],
            'not a URL'          => ['http://', null],
        ];
    }

    #[DataProvider('hosts')]
    public function testHost(string $url, ?string $expected): void
    {
        $this->assertSame($expected, DeadWebsites::host($url));
    }

    public function testRegistrableDomain(): void
    {
        $this->assertSame('example.com', DeadWebsites::registrableDomain('www.example.com'));
        $this->assertSame('example.com', DeadWebsites::registrableDomain('example.com'));
        $this->assertSame('wixsite.com', DeadWebsites::registrableDomain('jane.wixsite.com'));
    }

    public function testRdapReasons(): void
    {
        $now = new DateTimeImmutable('2026-12-12');

        $this->assertNull(DeadWebsites::rdapReason('example.com', null, $now), 'no response');
        $this->assertNull(DeadWebsites::rdapReason('example.com', self::registered(), $now));
        $this->assertNull(
            DeadWebsites::rdapReason('example.com', ['status' => 503, 'body' => ''], $now),
            'a server error'
        );

        $this->assertSame(
            'example.com isn’t registered',
            DeadWebsites::rdapReason('example.com', ['status' => 404, 'body' => ''], $now)
        );

        $this->assertSame(
            'example.com expired on 2026-03-01',
            DeadWebsites::rdapReason('example.com', self::registered('2026-03-01T00:00:00Z'), $now)
        );

        $this->assertSame(
            'example.com has lapsed (redemption period)',
            DeadWebsites::rdapReason('example.com', self::rdap(['status' => ['Redemption Period']]), $now)
        );
    }


    public function testBootstrapServers(): void
    {
        $json = json_encode(['services' => [
            [['com', 'net'], ['https://rdap.verisign.com/com/v1/']],
            [['org'], ['http://rdap.example/', 'https://rdap.publicinterestregistry.org/rdap']],
            [['zz'], ['http://insecure.example/']],
        ]]);

        $this->assertSame([
            'com' => 'https://rdap.verisign.com/com/v1/',
            'net' => 'https://rdap.verisign.com/com/v1/',
            'org' => 'https://rdap.publicinterestregistry.org/rdap/',
        ], DeadWebsites::bootstrapServers($json));
        $this->assertSame([], DeadWebsites::bootstrapServers('not JSON'));
    }

    public function testPageReasons(): void
    {
        $this->assertNull(DeadWebsites::pageReason('https://www.example.com/', '<h1>Delegate Jane Doe</h1>'));
        $this->assertSame(
            'it redirects to sedo.com, a domain parking or sales site',
            DeadWebsites::pageReason('https://www.sedo.com/search/details/?domain=example.com', '')
        );
        $this->assertSame(
            'it redirects to dan.com, a domain parking or sales site',
            DeadWebsites::pageReason('https://dan.com/buy-domain/example.com', '')
        );
        $this->assertNull(DeadWebsites::pageReason('https://jordan.com/', ''), 'not a subdomain of dan.com');
        $this->assertSame(
            'its page says “this domain is for sale”',
            DeadWebsites::pageReason('http://example.com/', "<p>This   domain\nis <b>for sale</b>!</p>")
        );
        $this->assertSame(
            'its page says “this domain isn’t connected to a website yet”',
            DeadWebsites::pageReason('http://example.com/', 'Looks like this domain isn&rsquo;t connected to a website yet!')
        );
    }

    public function testALiveSite(): void
    {
        $checker = new DeadWebsitesStub(
            ['example.com' => self::registered()],
            ['https://www.example.com/' => ['url' => 'https://www.example.com/', 'body' => '<h1>Jane Doe</h1>']],
        );
        $this->assertNull($checker->check('https://www.example.com/'));
    }

    public function testASiteThatsDownIsntReported(): void
    {
        $checker = new DeadWebsitesStub(
            ['example.com' => self::registered()],
            [],
            [],
            ['example.com'],
        );
        $this->assertNull($checker->check('http://example.com/'), 'the domain itself');

        $checker = new DeadWebsitesStub(
            ['example.com' => self::registered()],
            [],
            ['www.example.com'],
            ['example.com'],
        );
        $this->assertNull($checker->check('http://www.example.com/'), 'a host that resolves');

        $this->assertNull(new DeadWebsitesStub()->check('http://www.example.com/'), 'DNS failing altogether');
    }

    public function testAHostThatsGone(): void
    {
        $checker = new DeadWebsitesStub(['example.com' => self::registered()], [], [], ['example.com']);
        $this->assertSame(
            'www.example.com no longer exists, though example.com does',
            $checker->check('http://www.example.com/')
        );
    }

    public function testAnExpiredDomain(): void
    {
        $checker = new DeadWebsitesStub(['example.com' => self::registered('2020-01-01T00:00:00Z')]);
        $this->assertSame('example.com expired on 2020-01-01', $checker->check('www.example.com'));
    }

    public function testAParkedDomain(): void
    {
        $checker = new DeadWebsitesStub(
            ['example.com' => self::registered()],
            ['http://example.com' => ['url' => 'https://www.hugedomains.com/domain_profile.cfm?d=example.com', 'body' => '']],
        );
        $this->assertSame(
            'it redirects to hugedomains.com, a domain parking or sales site',
            $checker->check('http://example.com')
        );
    }

    public function testADomainIsLookedUpOnce(): void
    {
        $checker = new DeadWebsitesStub(['example.com' => self::registered()]);
        $checker->check('http://www.example.com/');
        $checker->check('http://example.com/jane');
        $this->assertSame(1, $checker->rdapRequests);
    }
}
