<?php
if (!defined('ABSPATH')) exit;

class WPSFC_CSV {
    private $fh;
    private $headerMap = [];
    private $path;

    public function __construct(string $path) {
        $this->path = $path;
        $this->fh = new SplFileObject($path, 'rb');
        $this->fh->setFlags(
            SplFileObject::READ_CSV |
            SplFileObject::SKIP_EMPTY |
            SplFileObject::DROP_NEW_LINE
        );
    }

    public function init(int $byteOffset = 0): void {
        if ($byteOffset > 0) {
            $this->fh->fseek($byteOffset);
        } else {
            $this->fh->rewind();
        }

        // Build header map from start of file (reliable even when resuming mid file)
        $tmp = new SplFileObject($this->path, 'rb');
        $tmp->setFlags(SplFileObject::READ_CSV | SplFileObject::SKIP_EMPTY | SplFileObject::DROP_NEW_LINE);
        $header = $tmp->fgetcsv();
        $this->buildHeaderMap($header ?: []);
        unset($tmp);

        // If starting from 0, advance main handle past header
        if ($byteOffset === 0) {
            $this->fh->rewind();
            $this->fh->fgetcsv();
        }
    }

    private function buildHeaderMap(array $header): void {
        $this->headerMap = [];
        foreach ($header as $i => $name) {
            $k = WPSFC_Utils::norm_header((string)$name);
            if ($k !== '') $this->headerMap[$k] = (int)$i;
        }
    }

    public function getHeaderMap(): array {
        return $this->headerMap;
    }

    public function readAssoc(): ?array {
        if ($this->fh->eof()) return null;
        $row = $this->fh->fgetcsv();
        if ($row === false || $row === null || $row === [null]) return null;

        $out = [];
        foreach ($this->headerMap as $col => $idx) {
            $out[$col] = isset($row[$idx]) ? (string)$row[$idx] : '';
        }
        $out['_byte'] = (int)$this->fh->ftell();
        return $out;
    }
}
