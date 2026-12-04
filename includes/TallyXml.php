<?php

class TallyXml
{
    public static function createImport(string $reportName): array
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;

        $envelope = $dom->createElement('ENVELOPE');
        $dom->appendChild($envelope);

        $header = self::append($dom, $envelope, 'HEADER');
        self::append($dom, $header, 'TALLYREQUEST', 'Import Data');

        $body = self::append($dom, $envelope, 'BODY');
        $importData = self::append($dom, $body, 'IMPORTDATA');
        $requestDescription = self::append($dom, $importData, 'REQUESTDESC');
        self::append($dom, $requestDescription, 'REPORTNAME', $reportName);
        $requestData = self::append($dom, $importData, 'REQUESTDATA');

        return [$dom, $requestData];
    }

    public static function append(DOMDocument $dom, DOMElement $parent, string $name, $value = null): DOMElement
    {
        $element = $dom->createElement($name);
        if ($value !== null) {
            $element->appendChild($dom->createTextNode((string)$value));
        }
        $parent->appendChild($element);

        return $element;
    }

    public static function appendMessage(DOMDocument $dom, DOMElement $requestData): DOMElement
    {
        $message = self::append($dom, $requestData, 'TALLYMESSAGE');
        $message->setAttribute('xmlns:UDF', 'TallyUDF');

        return $message;
    }

    public static function stockItemName(string $productName, $pages, string $varietyDisplay, string $varietyCode): string
    {
        $pageDigits = preg_replace('/[^0-9]/', '', (string)$pages);
        if (strcasecmp(trim($varietyDisplay), 'Micro Point') === 0) {
            $varietyDisplay = 'Maths Plain';
        }

        $varietyMap = [
            'SR' => 'RULED',
            'UR' => 'UNRULED',
            'DR' => 'DOUBLE LINE',
            'FR' => 'FOUR LINE',
            'MP' => 'MATHS PLAIN',
            'MR' => 'MATHS RULED',
            'SQ' => 'SQUARE',
            'CR' => 'CHECK RULED',
            'OS' => 'ONE SIDE RULED',
            'BL' => 'BLANK'
        ];
        $nameToCode = array_flip($varietyMap);
        $display = strtoupper(trim($varietyDisplay));
        $code = strtoupper(trim($varietyCode));

        if (preg_match('/^(.*?)\s*\(([A-Z0-9]+)\)$/i', $display, $matches)) {
            $display = trim($matches[1]);
            if ($code === '') {
                $code = trim($matches[2]);
            }
        }

        if (isset($varietyMap[$display]) && $code === '') {
            $code = $display;
            $display = $varietyMap[$code];
        } elseif (isset($varietyMap[$code]) && ($display === '' || $display === 'STANDARD')) {
            $display = $varietyMap[$code];
        } elseif ($code === '' && isset($nameToCode[$display])) {
            $code = $nameToCode[$display];
        }

        $name = preg_replace('/\s*\d+\s*(pages?|p)\b/i', '', strtoupper(trim($productName)));
        $parts = [trim($name)];
        if ($pageDigits !== '' && (int)$pageDigits > 0) {
            $parts[] = $pageDigits . 'P';
        }
        if ($display !== '' && $code !== '' && $display !== $code) {
            $parts[] = $display . ' (' . $code . ')';
        } elseif ($display !== '') {
            $parts[] = $display;
        } elseif ($code !== '') {
            $parts[] = $code;
        }

        return trim(implode(' ', array_filter($parts, 'strlen')));
    }

    public static function amount($value): string
    {
        return number_format(round((float)$value, 2), 2, '.', '');
    }

    public static function salesLedgerName($gstRate): string
    {
        $rate = round((float)$gstRate, 2);
        $supportedRates = [0.0, 5.0, 12.0, 18.0, 28.0];
        if (!in_array($rate, $supportedRates, true)) {
            return '';
        }

        return 'SALES ' . number_format($rate, 0, '.', '') . '%';
    }

    public static function fail(string $message): void
    {
        http_response_code(422);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Tally XML export blocked: ' . $message;
        exit();
    }
}
