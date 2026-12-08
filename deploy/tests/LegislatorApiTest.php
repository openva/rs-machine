<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/settings.inc.php';
require_once __DIR__ . '/../../includes/functions.inc.php';
require_once __DIR__ . '/../../includes/vendor/autoload.php';

/**
 * Import's double for LIS's Member API: it serves the saved responses in data/lis_api/, and never
 * goes to the network.
 */
final class ImportMemberApiFixtures extends Import
{
    private const DATA = __DIR__ . '/data/lis_api/';

    /** @var array<string,string> Member numbers' saved getmembersasync responses. */
    private const MEMBERS = [
        'S0085' => 'member_senate_S0085.json',
        'H0314' => 'member_house_H0314.json',
    ];

    protected function lis_api_request($path, array $query = [])
    {
        return match ($path) {
            '/Member/api/getmembersasync' => isset(self::MEMBERS[$query['memberNumber'] ?? ''])
                ? self::load(self::MEMBERS[$query['memberNumber']])
                : ['Members' => [], 'Success' => true],
            '/Member/api/getactivemembersasync' => self::load('active_members_all.json'),
            '/Member/api/getmemberscontactinformationlistasync' => self::load('contacts_all.json'),
            default => false,
        };
    }

    protected function http_get($url)
    {
        return false;
    }

    private static function load(string $file): array
    {
        return json_decode((string) file_get_contents(self::DATA . $file), true);
    }
}

/**
 * How Import::fetch_legislator_data_api() turns LIS's record of a member into ours, from saved
 * responses. (These were deploy/tests/legislators.php and legislators_api.php, which asked LIS
 * itself, and were skipped without LIS_KEY.)
 */
final class LegislatorApiTest extends TestCase
{
    private Import $import;

    protected function setUp(): void
    {
        $silent = new class () extends Log {
            public function put($message, $level = 3)
            {
                return true;
            }
        };
        $this->import = new ImportMemberApiFixtures($silent);
    }

    /**
     * @return array<string,array{string,string,array<string,mixed>}>
     */
    public static function memberProvider(): array
    {
        return [
            'a senator, by a short LIS ID' => ['senate', 'S85', [
                'name_formal' => 'Adam P. Ebbin',
                'name' => 'Ebbin, Adam',
                'name_formatted' => 'Sen. Adam Ebbin (D-Alexandria)',
                'shortname' => 'apebbin',
                'chamber' => 'senate',
                'district_id' => 319,
                'party' => 'D',
                'lis_id' => '85',
                'photo_url' => 'https://apps.senate.virginia.gov/Senator/images/member_photos/Ebbin39',
                'email' => 'senatorebbin@senate.virginia.gov',
                'address_richmond' => '611',
            ]],
            'a delegate' => ['house', 'H0314', [
                'name_formal' => 'Joshua G. Cole',
                'name' => 'Cole, Josh',
                'name_formatted' => 'Del. Josh Cole (D-Fredericksburg)',
                'shortname' => 'jgcole',
                'chamber' => 'house',
                'district_id' => 385,
                'party' => 'D',
                'lis_id' => 'H0314',
                'photo_url' => 'https://memdata.virginiageneralassembly.gov/images/display_image/H0314',
                'email' => 'DelJCole@house.virginia.gov',
                'address_richmond' => '1020',
            ]],
        ];
    }

    /**
     * @param array<string,mixed> $expected
     */
    #[DataProvider('memberProvider')]
    public function testAMembersRecordIsMapped(string $chamber, string $lis_id, array $expected): void
    {
        $legislator = $this->import->fetch_legislator_data_api($chamber, $lis_id);

        $this->assertIsArray($legislator, 'No legislator for ' . $lis_id . '.');
        foreach ($expected as $key => $value) {
            $this->assertArrayHasKey($key, $legislator);
            $this->assertEquals($value, $legislator[$key], $key . ' of ' . $lis_id);
        }
    }

    public function testAnUnknownMemberIsFalse(): void
    {
        $this->assertFalse($this->import->fetch_legislator_data_api('house', 'H9999'));
    }
}
