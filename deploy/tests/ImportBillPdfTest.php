<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/settings.inc.php';
require_once __DIR__ . '/../../includes/functions.inc.php';
require_once __DIR__ . '/../../includes/vendor/autoload.php';

/**
 * Import's double for LIS's legislation text API and its file downloads: it serves the saved
 * responses in data/bills/, and never goes to the network.
 */
final class ImportBillPdfFixtures extends Import
{
    /** @var array<string,array{body:string,status:int,content_type:string}> Downloads, by URL. */
    public array $downloads = [];

    /** @var string|false What the API's PDF-by-text-ID request returns. */
    public string|false $apiPdf = false;

    /** @var list<string> The API requests made, by path. */
    public array $requests = [];

    protected function lis_api_request($path, array $query = [])
    {
        $this->requests[] = $path;
        if ($path === '/LegislationText/api/getlegislationtextbyidasync'
            && ($query['legislationNumber'] ?? '') === 'HB1') {
            return json_decode((string) file_get_contents(__DIR__ . '/data/bills/HB1_text.json'), true);
        }

        return false;
    }

    protected function lis_api_request_binary($path, array $query = [], string $accept = 'application/octet-stream')
    {
        $this->requests[] = $path;

        return $this->apiPdf;
    }

    protected function performHttpDownload(string $url)
    {
        return $this->downloads[$url] ?? false;
    }
}

/**
 * How Import::get_bill_pdf_api(), which cron/download_pdfs.php uses, gets a bill's PDF from LIS,
 * from saved responses. (This was deploy/tests/bill_pdfs.php, which replaced the method it tested
 * with one that returned the saved PDF, so tested nothing, and was skipped without LIS_KEY.)
 */
final class ImportBillPdfTest extends TestCase
{
    private const PDF = __DIR__ . '/data/bills/HB1.pdf';

    private ImportBillPdfFixtures $import;
    private string $pdfUrl;
    private string $destination;

    protected function setUp(): void
    {
        $silent = new class () extends Log {
            public function put($message, $level = 3)
            {
                return true;
            }
        };
        $this->import = new ImportBillPdfFixtures($silent);
        $this->import->bill_number = 'HB1';
        $this->import->document_number = null;

        $text = json_decode((string) file_get_contents(__DIR__ . '/data/bills/HB1_text.json'), true);
        $this->pdfUrl = $text['TextsList'][0]['PDFFile'][0]['FileURL'];

        $this->destination = sys_get_temp_dir() . '/rs-machine-pdf-' . bin2hex(random_bytes(4)) . '.pdf';
    }

    protected function tearDown(): void
    {
        if (file_exists($this->destination)) {
            unlink($this->destination);
        }
    }

    private function serveThePdf(string $contentType = 'application/pdf'): void
    {
        $this->import->downloads[$this->pdfUrl] = [
            'body' => (string) file_get_contents(self::PDF),
            'status' => 200,
            'content_type' => $contentType,
        ];
    }

    public function testABillsPdfIsSaved(): void
    {
        $this->serveThePdf();

        $this->assertSame($this->destination, $this->import->get_bill_pdf_api($this->destination));
        $this->assertSame('%PDF', (string) file_get_contents($this->destination, false, null, 0, 4));
        $this->assertSame('application/pdf', mime_content_type($this->destination));
        $this->assertFileEquals(self::PDF, $this->destination);
        $this->assertSame('HB1', $this->import->document_number);
    }

    public function testWithoutADestinationThePdfIsReturned(): void
    {
        $this->serveThePdf();

        $this->assertSame(file_get_contents(self::PDF), $this->import->get_bill_pdf_api());
    }

    public function testWhenTheFileIsntAPdfItIsAskedForByTextId(): void
    {
        $this->import->downloads[$this->pdfUrl] = [
            'body' => '<html><body>Not found</body></html>',
            'status' => 200,
            'content_type' => 'text/html',
        ];
        $this->import->apiPdf = (string) file_get_contents(self::PDF);

        $this->assertSame($this->destination, $this->import->get_bill_pdf_api($this->destination));
        $this->assertFileEquals(self::PDF, $this->destination);
        $this->assertContains('/LegislationText/api/getdrafttextbylegislationtextidasync', $this->import->requests);
    }

    public function testWhenNeitherHasThePdfNothingIsSaved(): void
    {
        $this->assertFalse($this->import->get_bill_pdf_api($this->destination));
        $this->assertFileDoesNotExist($this->destination);
    }

    public function testAnUnknownBillHasNoPdf(): void
    {
        $this->import->bill_number = 'ZZ9999';

        $this->assertFalse($this->import->get_bill_pdf_api($this->destination));
        $this->assertFileDoesNotExist($this->destination);
    }
}
