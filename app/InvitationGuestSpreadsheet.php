<?php

namespace App;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use ZipArchive;

class InvitationGuestSpreadsheet
{
    public const MAX_FILE_BYTES = 2 * 1024 * 1024;

    private const MAX_XML_BYTES = 4 * 1024 * 1024;

    private const MAX_GUESTS = 1000;

    private const RELATIONSHIPS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const STRICT_RELATIONSHIPS = 'http://purl.oclc.org/ooxml/officeDocument/relationships';

    /**
     * @return list<array{name: string, salutation: ?string}>
     */
    public function read(string $encodedFile): array
    {
        $content = base64_decode($encodedFile, true);
        if ($content === false || $content === '') {
            $this->invalid('File Excel tidak dapat dibaca.');
        }
        if (strlen($content) > self::MAX_FILE_BYTES) {
            $this->invalid('Ukuran file Excel maksimal 2 MB.');
        }

        $path = tempnam(sys_get_temp_dir(), 'tamu-impor-');
        if ($path === false) {
            throw new RuntimeException('Unable to create the temporary guest spreadsheet.');
        }

        try {
            if (file_put_contents($path, $content) !== strlen($content)) {
                throw new RuntimeException('Unable to write the temporary guest spreadsheet.');
            }

            return $this->readArchive($path);
        } finally {
            unlink($path);
        }
    }

    /**
     * @return list<array{name: string, salutation: ?string}>
     */
    private function readArchive(string $path): array
    {
        $archive = new ZipArchive;
        if ($archive->open($path, ZipArchive::RDONLY) !== true) {
            $this->invalid('File Excel tidak dapat dibaca.');
        }

        try {
            $workbook = $this->readXml($archive, 'xl/workbook.xml');
            $relationships = $this->readXml($archive, 'xl/_rels/workbook.xml.rels');
            $worksheets = [];
            $sharedStringsPath = null;
            foreach ($relationships->getElementsByTagName('Relationship') as $relationship) {
                if ($relationship->getAttribute('TargetMode') === 'External') {
                    continue;
                }

                $type = $relationship->getAttribute('Type');
                if (str_ends_with($type, '/worksheet')) {
                    $worksheets[$relationship->getAttribute('Id')] = $relationship->getAttribute('Target');
                } elseif (str_ends_with($type, '/sharedStrings')) {
                    $sharedStringsPath = $relationship->getAttribute('Target');
                }
            }

            foreach ($workbook->getElementsByTagName('sheet') as $sheet) {
                $relationshipId = $sheet->getAttributeNS(self::RELATIONSHIPS, 'id')
                    ?: $sheet->getAttributeNS(self::STRICT_RELATIONSHIPS, 'id');
                if (isset($worksheets[$relationshipId])) {
                    $worksheet = $this->readXml($archive, $this->partPath($worksheets[$relationshipId]));

                    return $this->readGuests($worksheet, $this->readSharedStrings($archive, $sharedStringsPath));
                }
            }

            $this->invalid('Lembar kerja Excel tidak ditemukan.');
        } finally {
            $archive->close();
        }
    }

    private function partPath(string $target): string
    {
        $path = str_starts_with($target, '/') ? substr($target, 1) : 'xl/'.$target;
        if (! str_starts_with($path, 'xl/') || ! str_ends_with($path, '.xml') || array_intersect(explode('/', $path), ['', '.', '..'])) {
            $this->invalid('Struktur file Excel tidak valid.');
        }

        return $path;
    }

    private function readXml(ZipArchive $archive, string $path): DOMDocument
    {
        $xml = $archive->getFromName($path, self::MAX_XML_BYTES + 1);
        $document = new DOMDocument;
        if ($xml === false || $xml === '' || strlen($xml) > self::MAX_XML_BYTES
            || ! $document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)
            || $document->doctype !== null) {
            $this->invalid('Struktur file Excel tidak valid atau lembar kerja terlalu besar.');
        }

        return $document;
    }

    /**
     * @return list<string>
     */
    private function readSharedStrings(ZipArchive $archive, ?string $target): array
    {
        if ($target === null) {
            return [];
        }

        $document = $this->readXml($archive, $this->partPath($target));
        $xpath = new DOMXPath($document);
        $strings = [];
        foreach ($document->getElementsByTagName('si') as $item) {
            $strings[] = $this->richText($xpath, $item);
        }

        return $strings;
    }

    private function richText(DOMXPath $xpath, DOMElement $element): string
    {
        $text = '';
        foreach ($xpath->query('./*[local-name()="t"] | ./*[local-name()="r"]/*[local-name()="t"]', $element) as $part) {
            $text .= $part->textContent;
        }

        return $text;
    }

    /**
     * @param  list<string>  $sharedStrings
     */
    private function cellText(DOMXPath $xpath, ?DOMElement $cell, array $sharedStrings): string
    {
        if ($cell === null) {
            return '';
        }

        $inline = $cell->getElementsByTagName('is')->item(0);
        if ($inline instanceof DOMElement) {
            return Str::trim($this->richText($xpath, $inline));
        }

        $value = $cell->getElementsByTagName('v')->item(0)?->textContent ?? '';
        if ($cell->getAttribute('t') === 's') {
            if (! ctype_digit($value) || ! isset($sharedStrings[(int) $value])) {
                $this->invalid('Referensi teks pada file Excel tidak valid.');
            }

            $value = $sharedStrings[(int) $value];
        }

        return Str::trim($value);
    }

    /**
     * @param  list<string>  $sharedStrings
     * @return list<array{name: string, salutation: ?string}>
     */
    private function readGuests(DOMDocument $worksheet, array $sharedStrings): array
    {
        $guests = [];
        $headers = null;
        $xpath = new DOMXPath($worksheet);
        $rows = $xpath->query('/*[local-name()="worksheet"]/*[local-name()="sheetData"]/*[local-name()="row"]');

        foreach ($rows as $index => $row) {
            $cells = [];
            $nextColumn = 'A';
            foreach ($row->getElementsByTagName('c') as $cell) {
                $column = preg_match('/^([A-Z]{1,3})[0-9]+$/D', $cell->getAttribute('r'), $reference) ? $reference[1] : $nextColumn;
                $cells[$column] = $cell;
                $nextColumn = str_increment($column);
            }

            if ($headers === null) {
                $headers = $this->readHeaders($xpath, $cells, $sharedStrings);

                continue;
            }

            $name = $this->cellText($xpath, $cells[$headers['name']] ?? null, $sharedStrings);
            $salutation = $this->cellText($xpath, $cells[$headers['salutation'] ?? ''] ?? null, $sharedStrings);
            if ($name === '' && $salutation === '') {
                continue;
            }

            $rowNumber = (int) $row->getAttribute('r') ?: $index + 1;
            if ($name === '' || mb_strlen($name) > 160 || mb_strlen($salutation) > 80) {
                $this->invalid("Baris {$rowNumber} harus berisi Nama Tamu maksimal 160 karakter dan Kata Sapaan maksimal 80 karakter.");
            }
            if (count($guests) === self::MAX_GUESTS) {
                $this->invalid('Impor maksimal '.self::MAX_GUESTS.' tamu per file.');
            }

            $guests[] = ['name' => $name, 'salutation' => $salutation === '' ? null : $salutation];
        }

        if ($headers === null || $guests === []) {
            $this->invalid('File Excel tidak berisi data tamu untuk diimpor.');
        }

        return $guests;
    }

    /**
     * @param  array<string, DOMElement>  $cells
     * @param  list<string>  $sharedStrings
     * @return array{name: string, salutation?: string}|null
     */
    private function readHeaders(DOMXPath $xpath, array $cells, array $sharedStrings): ?array
    {
        $headers = [];
        $hasContent = false;
        foreach ($cells as $column => $cell) {
            $text = $this->cellText($xpath, $cell, $sharedStrings);
            $hasContent = $hasContent || $text !== '';
            $key = match (Str::lower(Str::squish($text))) {
                'nama tamu' => 'name',
                'kata sapaan' => 'salutation',
                default => null,
            };

            if ($key !== null) {
                if (isset($headers[$key])) {
                    $this->invalid('Kolom Nama Tamu dan Kata Sapaan hanya boleh muncul satu kali.');
                }
                $headers[$key] = $column;
            }
        }

        if (! $hasContent) {
            return null;
        }
        if (! isset($headers['name'])) {
            $this->invalid('Kolom Nama Tamu harus ada pada baris judul pertama.');
        }

        return $headers;
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }
}
