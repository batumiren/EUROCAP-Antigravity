<?php
declare(strict_types=1);

/**
 * Zero-dependency XLSX & CSV Reader/Writer for School EURO 2000 Inventory
 * Supports both PHP ZipArchive and pure-PHP ZIP fallback for maximum cPanel compatibility.
 */
class SimpleXlsxCsv
{
    public const HEADERS = [
        'ნივთის კოდი',
        'დასახელება',
        'ოთახი',
        'რაოდენობა',
        'მდგომარეობა',
        'სტატუსი',
        'ბოლო შემოწმების თარიღი',
        'აღწერა / შენიშვნა',
        'პასუხისმგებელი პირი',
        'რეგისტრაციის თარიღი',
        'არქივის მდგომარეობა',
    ];

    /**
     * Stream UTF-8 CSV (with UTF-8 BOM for Excel Georgian support) to output or string
     */
    public static function buildCsv(array $rows): string
    {
        $fp = fopen('php://temp', 'r+');
        // Write UTF-8 BOM so Microsoft Excel recognizes Georgian script immediately
        fwrite($fp, "\xEF\xBB\xBF");
        foreach ($rows as $row) {
            fputcsv($fp, $row, ',', '"', '\\');
        }
        rewind($fp);
        $csv = stream_get_contents($fp);
        fclose($fp);
        return $csv ?: '';
    }

    /**
     * Parse CSV file into array of rows
     */
    public static function parseCsvFile(string $filePath): array
    {
        $content = file_get_contents($filePath);
        if ($content === false) {
            throw new RuntimeException('ფაილის წაკითხვა ვერ მოხერხდა.');
        }
        // Strip UTF-8 BOM if present
        if (strncmp($content, "\xEF\xBB\xBF", 3) === 0) {
            $content = substr($content, 3);
        }
        // Detect delimiter (, or ;)
        $firstLine = strtok($content, "\r\n") ?: '';
        $delimiter = (substr_count($firstLine, ';') > substr_count($firstLine, ',')) ? ';' : ',';

        $fp = fopen('php://temp', 'r+');
        fwrite($fp, $content);
        rewind($fp);

        $rows = [];
        while (($data = fgetcsv($fp, 0, $delimiter, '"', '\\')) !== false) {
            if ($data === [null] || count(array_filter($data, fn($v) => trim((string)$v) !== '')) === 0) {
                continue;
            }
            $rows[] = array_map(fn($v) => trim((string)$v), $data);
        }
        fclose($fp);
        return $rows;
    }

    /**
     * Build a real native .xlsx binary string from rows (first row = header)
     */
    public static function buildXlsx(array $rows, string $sheetName = 'ინვენტარი'): string
    {
        $colWidths = [16, 44, 34, 12, 16, 22, 24, 48, 24, 22, 20];
        $colsXml = '<cols>';
        foreach ($colWidths as $i => $w) {
            $colNum = $i + 1;
            $colsXml .= '<col min="' . $colNum . '" max="' . $colNum . '" width="' . $w . '" customWidth="1"/>';
        }
        $colsXml .= '</cols>';

        $sheetRowsXml = [];
        foreach ($rows as $rIdx => $row) {
            $excelRow = $rIdx + 1;
            $isHeader = ($rIdx === 0);
            $cellsXml = '';
            foreach (array_values($row) as $cIdx => $val) {
                $colRef = self::idxToCol($cIdx) . $excelRow;
                $styleAttr = $isHeader ? ' s="1"' : ' s="0"';
                $strVal = (string)($val ?? '');
                if (!$isHeader && $cIdx === 3 && is_numeric($strVal)) {
                    $cellsXml .= '<c r="' . $colRef . '"' . $styleAttr . '><v>' . (int)$strVal . '</v></c>';
                } else {
                    $escaped = self::xmlEscape($strVal);
                    $cellsXml .= '<c r="' . $colRef . '" t="inlineStr"' . $styleAttr . '><is><t xml:space="preserve">' . $escaped . '</t></is></c>';
                }
            }
            $ht = $isHeader ? ' ht="24" customHeight="1"' : '';
            $sheetRowsXml[] = '<row r="' . $excelRow . '"' . $ht . '>' . $cellsXml . '</row>';
        }

        $totalRows = max(1, count($rows));
        $lastCol = self::idxToCol(max(0, count($rows[0] ?? self::HEADERS) - 1));
        $dimension = 'A1:' . $lastCol . $totalRows;

        $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<dimension ref="' . $dimension . '"/>'
            . '<sheetViews><sheetView tabSelected="1" workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . $colsXml
            . '<sheetData>' . implode('', $sheetRowsXml) . '</sheetData>'
            . '<autoFilter ref="' . $dimension . '"/>'
            . '</worksheet>';

        $files = [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
                . '</Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
                . '</Relationships>',
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . '<sheets><sheet name="' . self::xmlEscape($sheetName) . '" sheetId="1" r:id="rId1"/></sheets>'
                . '</workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
                . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
                . '</Relationships>',
            'xl/styles.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                . '<fonts count="2">'
                . '<font><sz val="11"/><name val="Sylfaen"/><family val="2"/></font>'
                . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Sylfaen"/><family val="2"/></font>'
                . '</fonts>'
                . '<fills count="3">'
                . '<fill><patternFill patternType="none"/></fill>'
                . '<fill><patternFill patternType="gray125"/></fill>'
                . '<fill><patternFill patternType="solid"><fgColor rgb="FF1E3A8A"/><bgColor indexed="64"/></patternFill></fill>'
                . '</fills>'
                . '<borders count="2">'
                . '<border><left/><right/><top/><bottom/><diagonal/></border>'
                . '<border><left style="thin"><color rgb="FFE2E8F0"/></left><right style="thin"><color rgb="FFE2E8F0"/></right><top style="thin"><color rgb="FFE2E8F0"/></top><bottom style="thin"><color rgb="FFE2E8F0"/></bottom><diagonal/></border>'
                . '</borders>'
                . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
                . '<cellXfs count="2">'
                . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1"><alignment vertical="center" wrapText="0"/></xf>'
                . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"><alignment vertical="center"/></xf>'
                . '</cellXfs>'
                . '</styleSheet>',
            'xl/worksheets/sheet1.xml' => $sheetXml,
        ];

        return self::createZipBinary($files);
    }

    /**
     * Parse .xlsx file into array of rows
     */
    public static function parseXlsxFile(string $filePath): array
    {
        $entries = self::extractZipEntries($filePath);
        $sharedStrings = [];
        if (isset($entries['xl/sharedStrings.xml'])) {
            $ssXml = @simplexml_load_string($entries['xl/sharedStrings.xml']);
            if ($ssXml !== false) {
                $ssXml->registerXPathNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                foreach ($ssXml->si as $si) {
                    if (isset($si->t)) {
                        $sharedStrings[] = (string)$si->t;
                    } else {
                        $parts = [];
                        foreach ($si->r as $run) {
                            $parts[] = (string)$run->t;
                        }
                        $sharedStrings[] = implode('', $parts);
                    }
                }
            }
        }

        // Find first worksheet
        $sheetContent = $entries['xl/worksheets/sheet1.xml'] ?? null;
        if ($sheetContent === null) {
            foreach ($entries as $name => $content) {
                if (strpos($name, 'xl/worksheets/sheet') === 0 && substr($name, -4) === '.xml') {
                    $sheetContent = $content;
                    break;
                }
            }
        }
        if ($sheetContent === null) {
            throw new RuntimeException('Excel-ის ფურცელი (sheet1.xml) ვერ მოიძებნა.');
        }

        $ws = @simplexml_load_string($sheetContent);
        if ($ws === false || !isset($ws->sheetData)) {
            throw new RuntimeException('Excel-ის ფაილი დაზიანებულია ან არასწორი ფორმატისაა.');
        }

        $rows = [];
        $maxCols = 11;
        foreach ($ws->sheetData->row as $rowEl) {
            $rowVals = [];
            foreach ($rowEl->c as $c) {
                $ref = (string)$c['r'];
                $colIdx = self::colRefToIdx($ref);
                $maxCols = max($maxCols, $colIdx + 1);
                $type = (string)$c['t'];
                $val = '';
                if ($type === 's') {
                    $sIdx = (int)((string)$c->v);
                    $val = $sharedStrings[$sIdx] ?? '';
                } elseif ($type === 'inlineStr') {
                    if (isset($c->is->t)) {
                        $val = (string)$c->is->t;
                    } elseif (isset($c->is->r)) {
                        $parts = [];
                        foreach ($c->is->r as $run) {
                            $parts[] = (string)$run->t;
                        }
                        $val = implode('', $parts);
                    }
                } else {
                    $val = isset($c->v) ? (string)$c->v : '';
                }
                $rowVals[$colIdx] = trim($val);
            }
            $normalized = [];
            $nonEmpty = false;
            for ($i = 0; $i < $maxCols; $i++) {
                $v = $rowVals[$i] ?? '';
                if ($v !== '') {
                    $nonEmpty = true;
                }
                $normalized[] = $v;
            }
            if ($nonEmpty) {
                $rows[] = $normalized;
            }
        }
        return $rows;
    }

    private static function idxToCol(int $index): string
    {
        $col = '';
        $n = $index + 1;
        while ($n > 0) {
            $rem = ($n - 1) % 26;
            $col = chr(65 + $rem) . $col;
            $n = intdiv($n - 1, 26);
        }
        return $col;
    }

    private static function colRefToIdx(string $ref): int
    {
        if (!preg_match('/^([A-Z]+)/i', $ref, $m)) {
            return 0;
        }
        $letters = strtoupper($m[1]);
        $idx = 0;
        $len = strlen($letters);
        for ($i = 0; $i < $len; $i++) {
            $idx = $idx * 26 + (ord($letters[$i]) - 64);
        }
        return $idx - 1;
    }

    private static function xmlEscape(string $str): string
    {
        // Strip invalid XML 1.0 control chars except tab, CR, LF
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $str) ?? $str;
        return htmlspecialchars($clean, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function createZipBinary(array $files): string
    {
        if (class_exists('ZipArchive')) {
            $tmp = tempnam(sys_get_temp_dir(), 'xlsx_');
            if ($tmp !== false) {
                $zip = new ZipArchive();
                if ($zip->open($tmp, ZipArchive::OVERWRITE | ZipArchive::CREATE) === true) {
                    foreach ($files as $name => $content) {
                        $zip->addFromString($name, $content);
                    }
                    $zip->close();
                    $bin = file_get_contents($tmp);
                    @unlink($tmp);
                    if ($bin !== false) {
                        return $bin;
                    }
                }
                @unlink($tmp);
            }
        }

        // Pure-PHP ZIP builder fallback (works even if ext-zip is disabled on cPanel)
        $localParts = '';
        $centralDir = '';
        $offset = 0;
        $count = 0;

        foreach ($files as $name => $data) {
            $uncompLen = strlen($data);
            $crc = crc32($data);
            $compData = gzdeflate($data, 6);
            $compLen = strlen($compData);
            $nameLen = strlen($name);

            $localHeader = pack(
                'VvvvvvVVVvv',
                0x04034b50,
                20,
                0,
                8,
                0,
                0,
                $crc,
                $compLen,
                $uncompLen,
                $nameLen,
                0
            ) . $name;

            $localParts .= $localHeader . $compData;

            $centralDir .= pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014b50,
                20,
                20,
                0,
                8,
                0,
                0,
                $crc,
                $compLen,
                $uncompLen,
                $nameLen,
                0,
                0,
                0,
                0,
                32,
                $offset
            ) . $name;

            $offset += strlen($localHeader) + $compLen;
            $count++;
        }

        $eocd = pack(
            'VvvvvVVv',
            0x06054b50,
            0,
            0,
            $count,
            $count,
            strlen($centralDir),
            $offset,
            0
        );

        return $localParts . $centralDir . $eocd;
    }

    private static function extractZipEntries(string $filePath): array
    {
        if (class_exists('ZipArchive')) {
            $zip = new ZipArchive();
            if ($zip->open($filePath) === true) {
                $entries = [];
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $name = $zip->getNameIndex($i);
                    if ($name !== false) {
                        $entries[$name] = (string)$zip->getFromIndex($i);
                    }
                }
                $zip->close();
                return $entries;
            }
        }

        // Pure-PHP ZIP reader fallback
        $bin = file_get_contents($filePath);
        if ($bin === false) {
            throw new RuntimeException('ფაილის წაკითხვა ვერ მოხერხდა.');
        }
        $eocdPos = strrpos($bin, "\x50\x4b\x05\x06");
        if ($eocdPos === false) {
            throw new RuntimeException('არასწორი XLSX (ZIP) ფორმატი.');
        }
        $eocd = unpack('vdisk/vcdDisk/viskEntries/vtotalEntries/VcdSize/VcdOffset', substr($bin, $eocdPos + 4, 16));
        $pos = $eocd['cdOffset'];
        $entries = [];
        for ($i = 0; $i < $eocd['totalEntries']; $i++) {
            $hdr = unpack('Vsig/vverMade/vverNeed/vflag/vmethod/vtime/vdate/Vcrc/VcompSize/VuncompSize/vnameLen/vextraLen/vcommentLen/vdiskStart/vintAttr/VextAttr/VlocalOffset', substr($bin, $pos, 46));
            $name = substr($bin, $pos + 46, $hdr['nameLen']);
            $pos += 46 + $hdr['nameLen'] + $hdr['extraLen'] + $hdr['commentLen'];

            $lPos = $hdr['localOffset'];
            $lHdr = unpack('vnameLen/vextraLen', substr($bin, $lPos + 26, 4));
            $dataStart = $lPos + 30 + $lHdr['nameLen'] + $lHdr['extraLen'];
            $raw = substr($bin, $dataStart, $hdr['compSize']);
            if ($hdr['method'] === 0) {
                $entries[$name] = $raw;
            } elseif ($hdr['method'] === 8) {
                $inflated = @gzinflate($raw);
                if ($inflated !== false) {
                    $entries[$name] = $inflated;
                }
            }
        }
        return $entries;
    }
}
