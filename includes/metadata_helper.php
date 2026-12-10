<?php
/**
 * includes/metadata_helper.php — Unified EPUB & PDF Metadata Reader, Writer, Cover Extractor & Lock Detector
 *
 * Handles:
 * 1. Detecting password-locked PDFs (open-password required vs owner/permissions-only) and DRM-locked EPUBs
 * 2. Reading metadata (Title of Book/Reference, Subject, Author, Place of Publication / Publisher,
 *    Year Published / Edition, Language, ISBN, Description, Cover Image) from .epub, unlocked .pdf,
 *    and owner/permissions-encrypted .pdf files
 * 3. Writing metadata back into unlocked .epub (OPF XML inside ZIP) and .pdf files
 *    (fast ISO 32000 incremental update supporting classic xref tables, /Type /XRef streams, and owner-only encryption)
 */

const EPUB_DC_NS  = 'http://purl.org/dc/elements/1.1/';
const EPUB_OPF_NS = 'http://www.idpf.org/2007/opf';

/**
 * Determine whether an e-book file (.pdf or .epub) is encrypted / locked against modification.
 */
function isEbookFileLocked(string $filePath, string $extOverride = ''): bool {
    if (!is_file($filePath)) {
        return false;
    }
    $ext = $extOverride !== '' ? strtolower($extOverride) : strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
    if ($ext === 'pdf') {
        return isPdfEncrypted($filePath);
    }
    if ($ext === 'epub') {
        return isEpubLocked($filePath);
    }
    return false;
}

/**
 * Check whether an EPUB archive cannot be opened or contains non-font DRM encryption.
 */
function isEpubLocked(string $filePath): bool {
    if (!class_exists('ZipArchive') || !is_file($filePath)) {
        return false;
    }
    $zip = new ZipArchive();
    if ($zip->open($filePath) !== true) {
        return true;
    }

    $encXml = $zip->getFromName('META-INF/encryption.xml');
    $zip->close();

    if ($encXml === false) {
        return false;
    }

    // Ignore benign IDPF/Adobe font obfuscation; treat actual content DRM as locked
    $dom = new DOMDocument();
    if (!@$dom->loadXML($encXml)) {
        return true;
    }

    $encNodes = $dom->getElementsByTagName('EncryptedData');
    foreach ($encNodes as $node) {
        $alg = '';
        $methods = $node->getElementsByTagName('EncryptionMethod');
        if ($methods->length > 0) {
            $alg = trim($methods->item(0)->getAttribute('Algorithm'));
        }
        $isFontObfuscation = (
            stripos($alg, 'idpf.org/2008/embedding') !== false ||
            stripos($alg, 'ns.adobe.com/pdf/enc#RC') !== false
        );
        if (!$isFontObfuscation) {
            return true;
        }
    }

    return false;
}

/**
 * Locate the byte offset reported by the final `startxref` marker at the end of a PDF.
 */
function pdfLocateActiveStartXref($fh, int $fileSize): ?int {
    if ($fileSize < 16) {
        return null;
    }
    $readLen = min($fileSize, 8192);
    fseek($fh, $fileSize - $readLen);
    $tail = fread($fh, $readLen);
    if ($tail === false) {
        return null;
    }

    if (preg_match_all('/startxref\s+(\d+)\s*%%EOF/s', $tail, $m) && !empty($m[1])) {
        $val = (int) end($m[1]);
        return ($val > 0 && $val < $fileSize) ? $val : null;
    }
    if (preg_match_all('/startxref\s+(\d+)/s', $tail, $m) && !empty($m[1])) {
        $val = (int) end($m[1]);
        return ($val > 0 && $val < $fileSize) ? $val : null;
    }

    return null;
}

/**
 * Walk the active PDF trailer/XRef chain starting at the final `startxref` offset.
 * Each section contains `type` ('classic'|'xref_stream'), `offset`, `dictText`, `rawBlock`, `prev`.
 */
function pdfReadTrailerChain($fh, int $fileSize, int $maxHops = 20): array {
    $startXref = pdfLocateActiveStartXref($fh, $fileSize);
    if ($startXref === null) {
        return [];
    }

    $sections = [];
    $visited  = [];
    $offset   = $startXref;

    for ($hop = 0; $hop < $maxHops && $offset > 0 && $offset < $fileSize && !isset($visited[$offset]); $hop++) {
        $visited[$offset] = true;
        fseek($fh, $offset);
        $blk = fread($fh, 131072);
        if ($blk === false || $blk === '') {
            break;
        }

        if (preg_match('/^\s*xref\b/', $blk)) {
            $pos = strpos($blk, 'trailer');
            while ($pos === false && !feof($fh) && strlen($blk) < 4194304) {
                $more = fread($fh, 131072);
                if ($more === false || $more === '') {
                    break;
                }
                $blk .= $more;
                $pos = strpos($blk, 'trailer');
            }
            if ($pos === false) {
                break;
            }
            $trailerRest = substr($blk, $pos, 16384);
            $dictText    = pdfExtractFirstDictionary($trailerRest);
            $sections[]  = [
                'type'     => 'classic',
                'offset'   => $offset,
                'dictText' => $dictText,
                'rawXref'  => substr($blk, 0, $pos),
                'prev'     => preg_match('/\/Prev\s+(\d+)/', $dictText, $pm) ? (int) $pm[1] : 0,
            ];
            $offset = end($sections)['prev'];
        } else {
            while (!feof($fh) && strpos($blk, 'stream') === false && strlen($blk) < 1048576) {
                $more = fread($fh, 131072);
                if ($more === false || $more === '') {
                    break;
                }
                $blk .= $more;
            }
            $posStream = strpos($blk, 'stream');
            if ($posStream === false) {
                break;
            }
            $headerText = substr($blk, 0, $posStream);
            $dictText   = pdfExtractFirstDictionary($headerText);
            if ($dictText === '' || stripos($dictText, '/XRef') === false) {
                break;
            }
            $sections[] = [
                'type'       => 'xref_stream',
                'offset'     => $offset,
                'dictText'   => $dictText,
                'streamStart'=> $offset + $posStream,
                'prev'       => preg_match('/\/Prev\s+(\d+)/', $dictText, $pm) ? (int) $pm[1] : 0,
            ];
            $offset = end($sections)['prev'];
        }
    }

    return $sections;
}

/**
 * ISO 32000 Standard Security fixed 32-byte padding string.
 */
const PDF_STANDARD_PADDING = "\x28\xBF\x4E\x5E\x4E\x75\x8A\x41\x64\x00\x4E\x56\xFF\xFA\x01\x08\x2E\x2E\x00\xB6\xD0\x68\x3E\x80\x2F\x0C\xA9\xFE\x64\x53\x69\x7A";

/**
 * Pure-PHP RC4 stream cipher (used symmetrically for PDF encryption & decryption).
 */
function pdfRc4Crypt(string $key, string $data): string {
    if ($data === '' || $key === '') {
        return $data;
    }
    $s    = range(0, 255);
    $j    = 0;
    $kLen = strlen($key);
    for ($i = 0; $i < 256; $i++) {
        $j     = ($j + $s[$i] + ord($key[$i % $kLen])) & 0xFF;
        $tmp   = $s[$i];
        $s[$i] = $s[$j];
        $s[$j] = $tmp;
    }

    $i    = 0;
    $j    = 0;
    $out  = $data;
    $dLen = strlen($data);
    for ($k = 0; $k < $dLen; $k++) {
        $i     = ($i + 1) & 0xFF;
        $j     = ($j + $s[$i]) & 0xFF;
        $tmp   = $s[$i];
        $s[$i] = $s[$j];
        $s[$j] = $tmp;
        $out[$k] = chr(ord($data[$k]) ^ $s[($s[$i] + $s[$j]) & 0xFF]);
    }
    return $out;
}

/**
 * ISO 32000-2 Algorithm 2.B hardened hash computation for Standard Security R=6.
 */
function pdfHashAlgorithm2B(string $pwd, string $salt, string $userKey48 = ''): string {
    $k = hash('sha256', $pwd . $salt . $userKey48, true);
    $round = 1;
    do {
        $k1 = str_repeat($pwd . $k . $userKey48, 64);
        $e  = openssl_encrypt(
            $k1,
            'aes-128-cbc',
            substr($k, 0, 16),
            OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING,
            substr($k, 16, 16)
        );
        if ($e === false) {
            return '';
        }
        $sum = 0;
        for ($idx = 0; $idx < 16; $idx++) {
            $sum += ord($e[$idx]);
        }
        $mod = $sum % 3;
        $alg = ($mod === 0) ? 'sha256' : (($mod === 1) ? 'sha384' : 'sha512');
        $k   = hash($alg, $e, true);
        $lastByte = ord(substr($e, -1));
        if ($round >= 64 && $lastByte <= ($round - 32)) {
            break;
        }
        $round++;
    } while ($round <= 320);

    return substr($k, 0, 32);
}

/**
 * Derive PDF encryption key for Standard Security R=2, 3, or 4 (ISO 32000-1 Algorithm 2).
 */
function pdfDeriveKeyR234(string $pwd, string $ownerHash, int $permP, string $id0, int $revR, int $keyLenBytes, bool $encryptMeta): string {
    $padded = substr($pwd . PDF_STANDARD_PADDING, 0, 32);
    $hashIn = $padded . $ownerHash . pack('V', $permP) . $id0;
    if ($revR >= 4 && !$encryptMeta) {
        $hashIn .= "\xFF\xFF\xFF\xFF";
    }
    $digest = md5($hashIn, true);
    if ($revR >= 3) {
        for ($i = 0; $i < 50; $i++) {
            $digest = md5(substr($digest, 0, $keyLenBytes), true);
        }
    }
    return substr($digest, 0, $keyLenBytes);
}

/**
 * Verify derived file key against Standard Security /U value for R=2, 3, or 4 (Algorithm 6).
 */
function pdfVerifyUserPwdR234(string $fileKey, string $userHash, string $id0, int $revR): bool {
    if ($revR === 2) {
        return strlen($userHash) === 32 && hash_equals($userHash, pdfRc4Crypt($fileKey, PDF_STANDARD_PADDING));
    }
    if (strlen($userHash) < 16) {
        return false;
    }
    $val = pdfRc4Crypt($fileKey, md5(PDF_STANDARD_PADDING . $id0, true));
    $kLen = strlen($fileKey);
    for ($i = 1; $i <= 19; $i++) {
        $k = '';
        for ($b = 0; $b < $kLen; $b++) {
            $k .= chr(ord($fileKey[$b]) ^ $i);
        }
        $val = pdfRc4Crypt($k, $val);
    }
    return hash_equals(substr($userHash, 0, 16), $val);
}

/**
 * Verify password against R=5 or R=6 /U and decrypt 32-byte file key from /UE (Algorithm 2.A / 11).
 */
function pdfUnlockStandardR56(string $pwd, string $userU, string $userUE, int $revR): ?string {
    if (strlen($userU) < 48 || strlen($userUE) < 32 || !function_exists('openssl_decrypt')) {
        return null;
    }
    $uCheck  = substr($userU, 0, 32);
    $valSalt = substr($userU, 32, 8);
    $keySalt = substr($userU, 40, 8);

    if ($revR === 5) {
        $computed = hash('sha256', $pwd . $valSalt, true);
        if (!hash_equals($uCheck, $computed)) {
            return null;
        }
        $interKey = hash('sha256', $pwd . $keySalt, true);
    } else {
        $computed = pdfHashAlgorithm2B($pwd, $valSalt);
        if ($computed === '' || !hash_equals($uCheck, $computed)) {
            return null;
        }
        $interKey = pdfHashAlgorithm2B($pwd, $keySalt);
        if ($interKey === '') {
            return null;
        }
    }

    $fileKey = openssl_decrypt(
        substr($userUE, 0, 32),
        'aes-256-cbc',
        $interKey,
        OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING,
        str_repeat("\0", 16)
    );
    return ($fileKey !== false && strlen($fileKey) === 32) ? $fileKey : null;
}

/**
 * Derive per-object encryption key (or global key for AES-256 V=5 / AESV3).
 */
function pdfComputeObjectKey(string $fileKey, int $objNum, int $genNum, string $method): string {
    if ($method === 'aesv3') {
        return $fileKey;
    }
    $in = $fileKey . substr(pack('V', $objNum), 0, 3) . substr(pack('V', $genNum), 0, 2);
    if ($method === 'aesv2') {
        $in .= 'sAlT';
    }
    $objKeyLen = min(16, strlen($fileKey) + 5);
    return substr(md5($in, true), 0, $objKeyLen);
}

/**
 * Encrypt or decrypt PDF string/stream raw bytes for a specific indirect object.
 */
function pdfCryptBytes(string $data, string $fileKey, int $objNum, int $genNum, string $method, bool $decrypt = true): string {
    if ($method === 'none' || $fileKey === '') {
        return $data;
    }
    $objKey = pdfComputeObjectKey($fileKey, $objNum, $genNum, $method);

    if ($method === 'rc4') {
        return pdfRc4Crypt($objKey, $data);
    }

    if ($method === 'aesv2' || $method === 'aesv3') {
        if (!function_exists('openssl_decrypt') || !function_exists('openssl_encrypt')) {
            return $data;
        }
        $cipher = ($method === 'aesv3') ? 'aes-256-cbc' : 'aes-128-cbc';
        if ($decrypt) {
            if (strlen($data) < 16) {
                return '';
            }
            $iv = substr($data, 0, 16);
            $ct = substr($data, 16);
            if ($ct === '' || (strlen($ct) % 16) !== 0) {
                return '';
            }
            $pt = openssl_decrypt($ct, $cipher, $objKey, OPENSSL_RAW_DATA, $iv);
            return $pt !== false ? $pt : '';
        }

        $iv = random_bytes(16);
        $ct = openssl_encrypt($data, $cipher, $objKey, OPENSSL_RAW_DATA, $iv);
        return ($ct !== false) ? ($iv . $ct) : $data;
    }

    return $data;
}

/**
 * Resolve PDF Standard Security status from trailer `/Encrypt` and attempt blank open-password unlock.
 * Returns `is_locked = true` ONLY when a user/open password is required or encryption is unsupported.
 */
function pdfGetSecurityContext($fh, int $fileSize, array $sections = []): array {
    $ctx = [
        'has_encrypt'      => false,
        'is_locked'        => false,
        'is_owner_only'    => false,
        'file_key'         => '',
        'str_crypt'        => 'none',
        'stm_crypt'        => 'none',
        'encrypt_metadata' => true,
        'encrypt_clause'   => '',
        'id_clause'        => '',
        'version'          => 0,
        'revision'         => 0,
    ];

    if (empty($sections)) {
        fseek($fh, 0);
        $head = fread($fh, 32768) ?: '';
        $tail = '';
        if ($fileSize > 32768) {
            $len = min($fileSize, 65536);
            fseek($fh, $fileSize - $len);
            $tail = fread($fh, $len) ?: '';
        }
        if (
            preg_match('/\/Encrypt(?:\s+\d+\s+\d+\s+R|\s*<<)/', $head) ||
            preg_match('/\/Encrypt(?:\s+\d+\s+\d+\s+R|\s*<<)/', $tail)
        ) {
            $ctx['has_encrypt'] = true;
            $ctx['is_locked']   = true;
        }
        return $ctx;
    }

    $encRefNum    = 0;
    $encInlineRaw = '';
    $id0Bytes     = '';

    foreach ($sections as $sec) {
        $dt     = (string) ($sec['dictText'] ?? '');
        $tokens = pdfParseDictTokens($dt);

        if (!$ctx['has_encrypt']) {
            if (preg_match('/\/Encrypt\s+(\d+\s+\d+\s+R)\b/', $dt, $em)) {
                $ctx['has_encrypt']    = true;
                $ctx['encrypt_clause'] = '/Encrypt ' . $em[1];
                $encRefNum             = (int) explode(' ', trim($em[1]))[0];
            } elseif (isset($tokens['Encrypt']) && $tokens['Encrypt']['type'] === 'dict') {
                $ctx['has_encrypt']    = true;
                $encInlineRaw          = $tokens['Encrypt']['raw'];
                $ctx['encrypt_clause'] = '/Encrypt ' . $encInlineRaw;
            }
        }

        if ($ctx['id_clause'] === '' && isset($tokens['ID']) && $tokens['ID']['type'] === 'arr') {
            $arrRaw = $tokens['ID']['raw'];
            $ctx['id_clause'] = '/ID ' . $arrRaw;
            if (preg_match('/^\[\s*((?:\((?:\\\\.|[^\\\\)])*\)|<[0-9a-fA-F\s]*>))/s', $arrRaw, $idm)) {
                $id0Bytes = pdfDecodeTokenBytes($idm[1]);
            }
        }
    }

    if (!$ctx['has_encrypt']) {
        return $ctx;
    }

    $encDictText = $encInlineRaw;
    if ($encDictText === '' && $encRefNum > 0) {
        $encRaw = pdfReadObjectRaw($fh, $fileSize, $sections, $encRefNum);
        if ($encRaw !== null) {
            $encDictText = pdfExtractFirstDictionary($encRaw);
        }
    }
    if ($encDictText === '') {
        $ctx['is_locked'] = true;
        return $ctx;
    }

    $ed     = pdfParseDictTokens($encDictText);
    $filter = isset($ed['Filter']['raw']) ? ltrim($ed['Filter']['raw'], '/') : '';
    if (strcasecmp($filter, 'Standard') !== 0) {
        $ctx['is_locked'] = true;
        return $ctx;
    }

    $verV    = isset($ed['V']['raw']) ? (int) $ed['V']['raw'] : 0;
    $revR    = isset($ed['R']['raw']) ? (int) $ed['R']['raw'] : 0;
    $permP   = isset($ed['P']['raw']) ? (int) $ed['P']['raw'] : 0;
    $encMeta = !isset($ed['EncryptMetadata']['raw']) || strcasecmp(trim($ed['EncryptMetadata']['raw']), 'false') !== 0;

    $ctx['version']          = $verV;
    $ctx['revision']         = $revR;
    $ctx['encrypt_metadata'] = $encMeta;

    if ($verV >= 1 && $verV <= 4 && $revR >= 2 && $revR <= 4) {
        $defaultBits = ($verV === 1) ? 40 : 128;
        $bits        = isset($ed['Length']['raw']) ? (int) $ed['Length']['raw'] : $defaultBits;
        if ($bits < 40 || $bits > 128 || ($bits % 8) !== 0) {
            $bits = $defaultBits;
        }
        $keyBytes = (int) ($bits / 8);

        $strCrypt = 'rc4';
        $stmCrypt = 'rc4';
        if ($verV === 4) {
            $cfMap = [];
            if (isset($ed['CF']) && $ed['CF']['type'] === 'dict') {
                $cfTokens = pdfParseDictTokens($ed['CF']['raw']);
                foreach ($cfTokens as $cfName => $cfTok) {
                    if ($cfTok['type'] === 'dict') {
                        $subTok = pdfParseDictTokens($cfTok['raw']);
                        $cfm    = isset($subTok['CFM']['raw']) ? ltrim($subTok['CFM']['raw'], '/') : 'None';
                        $authEv = isset($subTok['AuthEvent']['raw']) ? ltrim($subTok['AuthEvent']['raw'], '/') : 'DocOpen';
                        if (strcasecmp($authEv, 'DocOpen') !== 0 && strcasecmp($authEv, 'EFOpen') !== 0) {
                            $cfMap[$cfName] = 'unsupported';
                        } elseif (strcasecmp($cfm, 'AESV2') === 0) {
                            $cfMap[$cfName] = function_exists('openssl_decrypt') ? 'aesv2' : 'unsupported';
                        } elseif (strcasecmp($cfm, 'V2') === 0) {
                            $cfMap[$cfName] = 'rc4';
                        } elseif (strcasecmp($cfm, 'None') === 0) {
                            $cfMap[$cfName] = 'none';
                        } else {
                            $cfMap[$cfName] = 'unsupported';
                        }
                    }
                }
            }
            $strF     = isset($ed['StrF']['raw']) ? ltrim($ed['StrF']['raw'], '/') : 'Identity';
            $stmF     = isset($ed['StmF']['raw']) ? ltrim($ed['StmF']['raw'], '/') : 'Identity';
            $strCrypt = (strcasecmp($strF, 'Identity') === 0) ? 'none' : ($cfMap[$strF] ?? 'unsupported');
            $stmCrypt = (strcasecmp($stmF, 'Identity') === 0) ? 'none' : ($cfMap[$stmF] ?? 'unsupported');
            if ($strCrypt === 'unsupported' || $stmCrypt === 'unsupported') {
                $ctx['is_locked'] = true;
                return $ctx;
            }
        }

        $ownerO = isset($ed['O']) && $ed['O']['type'] === 'str' ? pdfDecodeTokenBytes($ed['O']['raw']) : '';
        $userU  = isset($ed['U']) && $ed['U']['type'] === 'str' ? pdfDecodeTokenBytes($ed['U']['raw']) : '';
        if (strlen($ownerO) < 32 || strlen($userU) < 32) {
            $ctx['is_locked'] = true;
            return $ctx;
        }

        $candidatePs = [$permP];
        if ($permP > 0 && $permP <= 65535) {
            $candidatePs[] = $permP | -65536;
        }

        foreach ($candidatePs as $candP) {
            $key = pdfDeriveKeyR234('', $ownerO, $candP, $id0Bytes, $revR, $keyBytes, $encMeta);
            if (pdfVerifyUserPwdR234($key, $userU, $id0Bytes, $revR)) {
                $ctx['is_locked']     = false;
                $ctx['is_owner_only'] = true;
                $ctx['file_key']      = $key;
                $ctx['str_crypt']     = $strCrypt;
                $ctx['stm_crypt']     = $stmCrypt;
                return $ctx;
            }
        }

        $ctx['is_locked'] = true;
        return $ctx;
    }

    if ($verV === 5 && ($revR === 5 || $revR === 6)) {
        $strF = isset($ed['StrF']['raw']) ? ltrim($ed['StrF']['raw'], '/') : 'StdCF';
        $stmF = isset($ed['StmF']['raw']) ? ltrim($ed['StmF']['raw'], '/') : 'StdCF';
        $strCrypt = (strcasecmp($strF, 'Identity') === 0) ? 'none' : 'aesv3';
        $stmCrypt = (strcasecmp($stmF, 'Identity') === 0) ? 'none' : 'aesv3';

        if (isset($ed['CF']) && $ed['CF']['type'] === 'dict') {
            $cfTokens = pdfParseDictTokens($ed['CF']['raw']);
            foreach (['StrF' => $strF, 'StmF' => $stmF] as $kind => $name) {
                if (strcasecmp($name, 'Identity') !== 0 && isset($cfTokens[$name]) && $cfTokens[$name]['type'] === 'dict') {
                    $subTok = pdfParseDictTokens($cfTokens[$name]['raw']);
                    $cfm    = isset($subTok['CFM']['raw']) ? ltrim($subTok['CFM']['raw'], '/') : 'AESV3';
                    $mapped = (strcasecmp($cfm, 'AESV3') === 0) ? 'aesv3' : ((strcasecmp($cfm, 'None') === 0) ? 'none' : 'unsupported');
                    if ($kind === 'StrF') {
                        $strCrypt = $mapped;
                    } else {
                        $stmCrypt = $mapped;
                    }
                }
            }
        }
        if ($strCrypt === 'unsupported' || $stmCrypt === 'unsupported' || !function_exists('openssl_decrypt')) {
            $ctx['is_locked'] = true;
            return $ctx;
        }

        $userU  = isset($ed['U']) && $ed['U']['type'] === 'str' ? pdfDecodeTokenBytes($ed['U']['raw']) : '';
        $userUE = isset($ed['UE']) && $ed['UE']['type'] === 'str' ? pdfDecodeTokenBytes($ed['UE']['raw']) : '';
        $fileKey = pdfUnlockStandardR56('', $userU, $userUE, $revR);
        if ($fileKey !== null) {
            $ctx['is_locked']     = false;
            $ctx['is_owner_only'] = true;
            $ctx['file_key']      = $fileKey;
            $ctx['str_crypt']     = $strCrypt;
            $ctx['stm_crypt']     = $stmCrypt;
            return $ctx;
        }

        $ctx['is_locked'] = true;
        return $ctx;
    }

    $ctx['is_locked'] = true;
    return $ctx;
}

/**
 * Authoritative PDF password check via active trailer / XRef chain.
 * Returns `false` when unencrypted OR protected only by an owner/permissions lock (blank open password).
 */
function isPdfEncrypted(string $filePath): bool {
    $fh = @fopen($filePath, 'rb');
    if (!$fh) {
        return false;
    }

    clearstatcache(true, $filePath);
    $fileSize = (int) filesize($filePath);
    if ($fileSize <= 0) {
        fclose($fh);
        return false;
    }
    $sections = pdfReadTrailerChain($fh, $fileSize);
    $secCtx   = pdfGetSecurityContext($fh, $fileSize, $sections);
    fclose($fh);

    return !empty($secCtx['is_locked']);
}

/**
 * Extract first balanced `<< ... >>` PDF dictionary starting at first `<<`.
 */
function pdfExtractFirstDictionary(string $text): string {
    $start = strpos($text, '<<');
    if ($start === false) {
        return '';
    }
    $len    = strlen($text);
    $depth  = 0;
    $inLit  = false;
    $litDep = 0;

    for ($i = $start; $i < $len; $i++) {
        $ch = $text[$i];
        if ($inLit) {
            if ($ch === '\\') {
                $i++;
                continue;
            }
            if ($ch === '(') {
                $litDep++;
            } elseif ($ch === ')') {
                $litDep--;
                if ($litDep <= 0) {
                    $inLit = false;
                }
            }
            continue;
        }
        if ($ch === '(') {
            $inLit  = true;
            $litDep = 1;
            continue;
        }
        if ($ch === '<' && ($i + 1 < $len) && $text[$i + 1] === '<') {
            $depth++;
            $i++;
        } elseif ($ch === '>' && ($i + 1 < $len) && $text[$i + 1] === '>') {
            $depth--;
            $i++;
            if ($depth <= 0) {
                return substr($text, $start, ($i - $start) + 1);
            }
        }
    }

    return '';
}

/**
 * Clean EPUB/PDF HTML description text into readable plain text.
 */
function normalizeBookDescription(string $raw): string {
    $text = trim($raw);
    if ($text === '') {
        return '';
    }
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    // Second decode handles double-encoded entities often generated by Calibre
    if (preg_match('/&(?:amp|lt|gt|quot|nbsp|#\d+);/i', $text)) {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    $text = preg_replace('/<\/(p|div|li|h[1-6]|tr)>/i', "\n", $text);
    $text = preg_replace('/<br\s*\/?>/i', "\n", $text);
    $text = strip_tags($text);
    $text = str_replace("\xC2\xA0", ' ', $text);
    $text = preg_replace('/\r\n?/', "\n", $text);
    $text = preg_replace('/[ \t]+/', ' ', $text);
    $text = preg_replace('/ *\n */', "\n", $text);
    $text = preg_replace('/\n{3,}/', "\n\n", $text);
    $text = trim($text);
    // Ignore Adobe PDF / XMP schema definition comments emitted as document descriptions
    if (preg_match('/^(?:UUID based identifier for specific incarnation of a document|A name object indicating whether the document has been modified to include trapping information)\.?$/i', $text)) {
        return '';
    }
    return $text;
}

/**
 * Normalize comma/semicolon-separated topic tags into a clean deduplicated `, `-joined string.
 */
function normalizeBookTagsString(string $raw, int $maxLen = 500): string {
    $clean = trim(preg_replace('/\s+/', ' ', $raw));
    if ($clean === '') {
        return '';
    }

    $parts  = preg_split('/\s*[,;]+\s*/', $clean, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $out    = [];
    $seen   = [];
    $curLen = 0;

    foreach ($parts as $p) {
        $tok = trim($p);
        if ($tok === '' || preg_match('/^(untitled|null|n\/a|none|unknown)$/i', $tok)) {
            continue;
        }
        $key = mb_strtolower($tok, 'UTF-8');
        if (isset($seen[$key])) {
            continue;
        }
        $addLen = ($curLen > 0 ? 2 : 0) + mb_strlen($tok, 'UTF-8');
        if ($curLen + $addLen > $maxLen) {
            if ($curLen === 0) {
                $out[] = mb_substr($tok, 0, $maxLen);
            }
            break;
        }
        $seen[$key] = true;
        $out[]      = $tok;
        $curLen    += $addLen;
    }

    return implode(', ', $out);
}

/**
 * Filter out common exporter/scanner garbage values on auto-discovery while keeping real titles/authors.
 */
function isPlausibleBookMetaString(string $val, string $field = 'title'): bool {
    $clean = trim(preg_replace('/\s+/', ' ', $val));
    if ($clean === '' || mb_strlen($clean) < 2) {
        return false;
    }
    if (preg_match('/^(untitled|binder|document|admin|user|unknown|test|default|blank page|cover|null|n\/a|none)$/i', $clean)) {
        return false;
    }
    if (preg_match('/\.(tmp|eps|indd|qxp|docx?|xlsx?|pptx?|pdf)$/i', $clean)) {
        return false;
    }
    if (preg_match('/^(uuid:|https?:\/\/|microsoft word|adobe indesign|acrobat distiller|intechopen_)/i', $clean)) {
        return false;
    }
    if ($field === 'title' && (mb_strlen($clean) < 4 || preg_match('/^\d{6,}$/', $clean))) {
        return false;
    }
    if (preg_match('/^(mdpi|springer|elsevier|wiley|taylor & francis|cambridge|oxford)$/i', $clean) && $field !== 'publisher') {
        return false;
    }
    return true;
}

/**
 * Extract 4-digit year from an ISO timestamp or PDF D:YYYY... date string.
 */
function extractYearFromDateString(string $dateStr): string {
    $s = trim($dateStr);
    if ($s === '') {
        return '';
    }
    if (preg_match('/^(?:D:)?(1[89]\d{2}|20\d{2})\b/', $s, $m)) {
        return $m[1];
    }
    if (preg_match('/\b(1[89]\d{2}|20\d{2})\b/', $s, $m)) {
        return $m[1];
    }
    return '';
}

/**
 * Normalize an ISBN string and reject non-ISBN identifiers (UUIDs, DOIs, URLs).
 */
function normalizeIsbnString(string $raw): string {
    $clean = str_replace("\xEF\xBB\xBF", '', $raw);
    $clean = trim(preg_replace('/\s+/', ' ', $clean));
    if ($clean === '') {
        return '';
    }

    if (preg_match('/^(?:urn:uuid:|uuid:|https?:\/\/|doi:|calibre:|google:)/i', $clean)) {
        return '';
    }

    $clean = preg_replace('/^(?:urn:isbn:|isbn-13:|isbn-10:|isbn)\s*[:#]?\s*/i', '', $clean);
    $clean = trim($clean, " \t\n\r\0\x0B:;,.()");
    if ($clean === '') {
        return '';
    }

    if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $clean)) {
        return '';
    }

    return mb_substr($clean, 0, 50);
}

/**
 * Check whether a normalized string matches an ISBN-10 or ISBN-13 pattern.
 */
function isIsbnFormatMatch(string $val): bool {
    return (bool) preg_match('/^(?:97[89][-\s]?(?:\d[-\s]?){9}\d|\d[-\s]?(?:\d[-\s]?){7}\d[-\s]?[\dXx])$/', $val);
}

/**
 * Remove accidental exact half-string concatenation doubles and UTF-8 BOM markers from metadata strings.
 */
function dedupeRepeatedBookString(string $val): string {
    $clean = str_replace("\xEF\xBB\xBF", '', $val);
    $clean = trim(preg_replace('/\s+/', ' ', $clean));
    $len = strlen($clean);
    if ($len >= 20 && $len % 2 === 0) {
        $half = (int) ($len / 2);
        if (substr($clean, 0, $half) === substr($clean, $half)) {
            return substr($clean, 0, $half);
        }
    }
    return $clean;
}

/**
 * Combine publication year and optional edition value into the school's "Year Published / Edition" format.
 */
function formatEditionYearPair(string $year, string $edition): string {
    $y = trim($year);
    $e = trim($edition);
    if ($e !== '' && preg_match('/^\d+$/', $e)) {
        $n = (int) $e;
        $mod100 = $n % 100;
        if ($mod100 >= 11 && $mod100 <= 13) {
            $suffix = 'th';
        } else {
            $suffix = ([1 => 'st', 2 => 'nd', 3 => 'rd'][$n % 10] ?? 'th');
        }
        $e = $n . $suffix . ' ed.';
    }
    if ($y !== '' && $e !== '') {
        return mb_substr($y . ' / ' . $e, 0, 100);
    }
    return mb_substr($y !== '' ? $y : $e, 0, 100);
}

/**
 * Locate the OPF file path inside an open EPUB ZipArchive.
 */
function findEpubOpfPath(ZipArchive $zip): ?string {
    $containerXml = $zip->getFromName('META-INF/container.xml');
    if ($containerXml !== false) {
        $dom = new DOMDocument();
        if (@$dom->loadXML($containerXml)) {
            $rootfiles = $dom->getElementsByTagName('rootfile');
            foreach ($rootfiles as $rf) {
                $fullPath = trim($rf->getAttribute('full-path'));
                if ($fullPath !== '' && $zip->locateName($fullPath) !== false) {
                    return $fullPath;
                }
            }
        }
    }

    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        if (preg_match('/\.opf$/i', $name)) {
            return $name;
        }
    }

    return null;
}

/**
 * Save extracted EPUB cover image bytes to `assets/uploads/covers/` cleanly.
 */
function saveExtractedCoverAsset(string $bytes, string $mimeOrExt, string $coverKey): ?string {
    if ($bytes === '' || strlen($bytes) < 64) {
        return null;
    }

    $extMap = [
        'image/jpeg' => 'jpg',
        'image/jpg'  => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'jpeg'       => 'jpg',
        'jpg'        => 'jpg',
        'png'        => 'png',
        'webp'       => 'webp',
    ];
    $key = strtolower(trim($mimeOrExt));
    $ext = $extMap[$key] ?? '';

    $coverDir = dirname(__DIR__) . '/assets/uploads/covers';
    if (!is_dir($coverDir)) {
        @mkdir($coverDir, 0777, true);
    }

    $safeKey = preg_replace('/[^a-zA-Z0-9_-]/', '', $coverKey);
    if ($safeKey === '') {
        $safeKey = substr(sha1($bytes), 0, 16);
    }

    if ($ext === '' && function_exists('imagecreatefromstring')) {
        $im = @imagecreatefromstring($bytes);
        if ($im !== false) {
            $fileName = 'cover_auto_' . $safeKey . '.jpg';
            $destAbs  = $coverDir . '/' . $fileName;
            @imagejpeg($im, $destAbs, 88);
            imagedestroy($im);
            if (is_file($destAbs)) {
                return 'assets/uploads/covers/' . $fileName;
            }
        }
        return null;
    }

    if ($ext === '') {
        return null;
    }

    $fileName = 'cover_auto_' . $safeKey . '.' . $ext;
    $destAbs  = $coverDir . '/' . $fileName;
    if (!is_file($destAbs)) {
        if (@file_put_contents($destAbs, $bytes) === false) {
            return null;
        }
    }

    return 'assets/uploads/covers/' . $fileName;
}

/**
 * Decode a base64 data:image/... URL (e.g., Page-1 PDF canvas capture) and persist it cleanly.
 */
function saveRenderedCoverDataUrl(string $dataUrl, string $coverKey = ''): ?string {
    $dataUrl = trim($dataUrl);
    if ($dataUrl === '') {
        return null;
    }
    if (!preg_match('/^data:(image\/(?:jpeg|jpg|png|webp));base64,([A-Za-z0-9+\/\r\n=]+)$/i', $dataUrl, $m)) {
        return null;
    }
    $bytes = base64_decode(preg_replace('/\s+/', '', $m[2]), true);
    if ($bytes === false || strlen($bytes) < 64 || strlen($bytes) > 5 * 1024 * 1024) {
        return null;
    }
    if (function_exists('getimagesizefromstring') && @getimagesizefromstring($bytes) === false) {
        return null;
    }
    $uniqueKey = $coverKey !== '' ? $coverKey : (time() . '_' . bin2hex(random_bytes(4)));
    return saveExtractedCoverAsset($bytes, strtolower($m[1]), $uniqueKey);
}

/**
 * Read metadata (and optional cover asset) from an .epub file.
 */
function readEpubMetadata(string $filePath, bool $extractCover = false, string $coverKey = '', bool $includeCoverPreview = false): array {
    $result = [
        'locked'                 => false,
        'title'                  => null,
        'subject'                => null,
        'campus'                 => null,
        'author'                 => null,
        'publisher'              => null,
        'year_published_edition' => null,
        'language'               => null,
        'isbn'                   => null,
        'tags'                   => null,
        'description'            => null,
        'cover_image'            => null,
        'cover_preview'          => null,
    ];

    if (!class_exists('ZipArchive') || !is_file($filePath)) {
        return $result;
    }
    if (isEpubLocked($filePath)) {
        $result['locked'] = true;
        return $result;
    }

    $zip = new ZipArchive();
    if ($zip->open($filePath) !== true) {
        $result['locked'] = true;
        return $result;
    }

    $opfPath = findEpubOpfPath($zip);
    if ($opfPath === null) {
        $zip->close();
        return $result;
    }

    $opfXml = $zip->getFromName($opfPath);
    if ($opfXml === false) {
        $zip->close();
        return $result;
    }

    $dom = new DOMDocument();
    $prevUseErrors = libxml_use_internal_errors(true);
    $loaded = $dom->loadXML($opfXml);
    libxml_clear_errors();
    libxml_use_internal_errors($prevUseErrors);

    if (!$loaded) {
        $zip->close();
        return $result;
    }

    $xp = new DOMXPath($dom);
    $xp->registerNamespace('dc', EPUB_DC_NS);
    $xp->registerNamespace('opf', EPUB_OPF_NS);

    $titleVal = trim(preg_replace('/\s+/', ' ', $xp->evaluate('string(//*[local-name()="metadata"]//*[local-name()="title"][1])')));
    if ($titleVal !== '') {
        $result['title'] = mb_substr($titleVal, 0, 255);
    }

    // Subject: strictly read explicit JHCSC round-trip meta (keep separate from topic <dc:subject> tags)
    $jhcscSubject = '';
    foreach ($xp->query('//*[local-name()="metadata"]//*[local-name()="meta"][@name="jhcsc:subject" or @property="jhcsc:subject"]') as $sMeta) {
        $cand = trim(preg_replace('/\s+/', ' ', (string) ($sMeta->getAttribute('content') ?: $sMeta->textContent)));
        if ($cand !== '') {
            $jhcscSubject = $cand;
            break;
        }
    }
    if ($jhcscSubject !== '') {
        $result['subject'] = mb_substr($jhcscSubject, 0, 255);
    }

    // Topic Tags: prefer explicit jhcsc:tags meta, else collect <dc:subject> tags cleanly
    $jhcscTags = '';
    foreach ($xp->query('//*[local-name()="metadata"]//*[local-name()="meta"][@name="jhcsc:tags" or @property="jhcsc:tags"]') as $tMeta) {
        $cand = normalizeBookTagsString((string) ($tMeta->getAttribute('content') ?: $tMeta->textContent));
        if ($cand !== '') {
            $jhcscTags = $cand;
            break;
        }
    }
    if ($jhcscTags !== '') {
        $result['tags'] = $jhcscTags;
    } else {
        $tagParts = [];
        foreach ($xp->query('//*[local-name()="metadata"]//*[local-name()="subject"]') as $sNode) {
            $sTxt = trim(preg_replace('/\s+/', ' ', $sNode->textContent));
            if ($sTxt !== '') {
                $tagParts[] = $sTxt;
            }
        }
        $normTags = normalizeBookTagsString(implode(', ', $tagParts));
        if ($normTags !== '') {
            $result['tags'] = $normTags;
        }
    }

    // Campus (JHCSC round-trip meta)
    foreach ($xp->query('//*[local-name()="metadata"]//*[local-name()="meta"][@name="jhcsc:campus" or @property="jhcsc:campus"]') as $cMeta) {
        $cand = trim(preg_replace('/\s+/', ' ', (string) ($cMeta->getAttribute('content') ?: $cMeta->textContent)));
        if ($cand !== '') {
            $result['campus'] = mb_substr($cand, 0, 100);
            break;
        }
    }

    // Authors: prefer explicit opf:role="aut", EPUB 3 role refines="aut", or untagged dc:creator
    $epub3Roles = [];
    foreach ($xp->query('//*[local-name()="metadata"]//*[local-name()="meta"][@property="role"][@refines]') as $rNode) {
        $refId = ltrim(trim($rNode->getAttribute('refines')), '#');
        if ($refId !== '') {
            $epub3Roles[$refId] = strtolower(trim($rNode->textContent));
        }
    }

    $creators = [];
    $allCreators = [];
    foreach ($xp->query('//*[local-name()="metadata"]//*[local-name()="creator"]') as $cNode) {
        $txt = dedupeRepeatedBookString($cNode->textContent);
        if ($txt === '') {
            continue;
        }
        $allCreators[] = $txt;
        $role = strtolower(trim($cNode->getAttributeNS(EPUB_OPF_NS, 'role') ?: $cNode->getAttribute('opf:role')));
        if ($role === '') {
            $cid = trim($cNode->getAttribute('id'));
            if ($cid !== '' && isset($epub3Roles[$cid])) {
                $role = $epub3Roles[$cid];
            }
        }
        if ($role === '' || $role === 'aut') {
            $creators[] = $txt;
        }
    }
    $chosenAuthors = !empty($creators) ? $creators : $allCreators;
    $chosenAuthors = array_values(array_unique($chosenAuthors));
    if (!empty($chosenAuthors)) {
        $result['author'] = mb_substr(implode(', ', $chosenAuthors), 0, 255);
    }

    $pubVal = trim(preg_replace('/\s+/', ' ', $xp->evaluate('string(//*[local-name()="metadata"]//*[local-name()="publisher"][1])')));
    if ($pubVal !== '') {
        $result['publisher'] = mb_substr($pubVal, 0, 255);
    }

    // Year / Edition: check JHCSC round-trip meta (OPF2 @name or EPUB3 @property), then <dc:date>
    $jhcscYearEd = '';
    foreach ($xp->query('//*[local-name()="metadata"]//*[local-name()="meta"][@name="jhcsc:year_published_edition" or @property="jhcsc:year_published_edition"]') as $mNode) {
        $cand = trim($mNode->getAttribute('content') ?: $mNode->textContent);
        if ($cand !== '') {
            $jhcscYearEd = $cand;
            break;
        }
    }
    if ($jhcscYearEd !== '') {
        $result['year_published_edition'] = mb_substr($jhcscYearEd, 0, 100);
    } else {
        $pubDate = '';
        $anyDate = '';
        foreach ($xp->query('//*[local-name()="metadata"]//*[local-name()="date"]') as $dNode) {
            $dText = trim($dNode->textContent);
            if ($dText === '') {
                continue;
            }
            $event = strtolower(trim($dNode->getAttributeNS(EPUB_OPF_NS, 'event') ?: $dNode->getAttribute('opf:event')));
            if ($event === 'publication') {
                $pubDate = $dText;
                break;
            }
            if ($anyDate === '' && $event !== 'modification') {
                $anyDate = $dText;
            }
        }
        $yearStr = extractYearFromDateString($pubDate !== '' ? $pubDate : $anyDate);
        if ($yearStr !== '') {
            $result['year_published_edition'] = $yearStr;
        }
    }

    $langVal = trim($xp->evaluate('string(//*[local-name()="metadata"]//*[local-name()="language"][1])'));
    if ($langVal !== '') {
        $result['language'] = mb_substr($langVal, 0, 50);
    }

    // ISBN: check explicit JHCSC round-trip meta first, then <dc:identifier> ISBN entries
    $jhcscIsbn = '';
    foreach ($xp->query('//*[local-name()="metadata"]//*[local-name()="meta"][@name="jhcsc:isbn" or @property="jhcsc:isbn"]') as $mNode) {
        $cand = normalizeIsbnString((string) ($mNode->getAttribute('content') ?: $mNode->textContent));
        if ($cand !== '') {
            $jhcscIsbn = $cand;
            break;
        }
    }
    if ($jhcscIsbn !== '') {
        $result['isbn'] = $jhcscIsbn;
    } else {
        foreach ($xp->query('//*[local-name()="metadata"]//*[local-name()="identifier"]') as $idNode) {
            $rawId  = trim($idNode->textContent);
            $scheme = strtolower(trim(
                $idNode->getAttributeNS(EPUB_OPF_NS, 'scheme')
                ?: ($idNode->getAttribute('opf:scheme') ?: $idNode->getAttribute('scheme'))
            ));
            $cleaned = normalizeIsbnString($rawId);
            if ($cleaned === '') {
                continue;
            }
            if ($scheme === 'isbn' || stripos($rawId, 'urn:isbn:') === 0 || isIsbnFormatMatch($cleaned)) {
                $result['isbn'] = $cleaned;
                break;
            }
        }
    }

    $descRaw = $xp->evaluate('string(//*[local-name()="metadata"]//*[local-name()="description"][1])');
    $descClean = normalizeBookDescription($descRaw);
    if ($descClean !== '') {
        $result['description'] = $descClean;
    }

    if ($extractCover || $includeCoverPreview) {
        $coverZipPath = findEpubCoverZipPath($zip, $xp, $opfPath);
        if ($coverZipPath !== null) {
            $coverBytes = $zip->getFromName($coverZipPath);
            if ($coverBytes !== false) {
                $ext = strtolower(pathinfo($coverZipPath, PATHINFO_EXTENSION));
                if ($extractCover) {
                    $result['cover_image'] = saveExtractedCoverAsset(
                        $coverBytes,
                        $ext,
                        $coverKey !== '' ? $coverKey : md5($filePath)
                    );
                }
                if ($includeCoverPreview && strlen($coverBytes) > 0 && strlen($coverBytes) <= 2 * 1024 * 1024) {
                    $mime = 'image/jpeg';
                    if ($ext === 'png') {
                        $mime = 'image/png';
                    } elseif ($ext === 'webp') {
                        $mime = 'image/webp';
                    } elseif ($ext === 'gif') {
                        $mime = 'image/gif';
                    }
                    $result['cover_preview'] = 'data:' . $mime . ';base64,' . base64_encode($coverBytes);
                }
            }
        }
    }

    $zip->close();
    return $result;
}

/**
 * Find the internal ZIP path of an EPUB's cover image using OPF metadata & manifest.
 */
function findEpubCoverZipPath(ZipArchive $zip, DOMXPath $xp, string $opfPath): ?string {
    $opfDir = dirname($opfPath);
    $prefix = ($opfDir === '.' || $opfDir === '\\' || $opfDir === '') ? '' : (rtrim(str_replace('\\', '/', $opfDir), '/') . '/');

    $coverId = '';
    foreach ($xp->query('//*[local-name()="metadata"]//*[local-name()="meta"][@name="cover"]') as $m) {
        $c = trim($m->getAttribute('content'));
        if ($c !== '') {
            $coverId = $c;
            break;
        }
    }

    $candidateHref = '';
    if ($coverId !== '') {
        foreach ($xp->query('//*[local-name()="manifest"]//*[local-name()="item"]') as $it) {
            if ($it->getAttribute('id') === $coverId && stripos($it->getAttribute('media-type'), 'image/') === 0) {
                $candidateHref = $it->getAttribute('href');
                break;
            }
        }
    }

    // EPUB 3 cover-image property or cover ID fallback
    if ($candidateHref === '') {
        foreach ($xp->query('//*[local-name()="manifest"]//*[local-name()="item"]') as $it) {
            $props = strtolower($it->getAttribute('properties'));
            $mime  = strtolower($it->getAttribute('media-type'));
            if (stripos($mime, 'image/') === 0 && (strpos($props, 'cover-image') !== false || stripos($it->getAttribute('id'), 'cover') !== false)) {
                $candidateHref = $it->getAttribute('href');
                break;
            }
        }
    }

    if ($candidateHref === '') {
        return null;
    }

    $resolved = $prefix . ltrim(urldecode($candidateHref), '/');
    if ($zip->locateName($resolved) !== false) {
        return $resolved;
    }
    $rawPath = $prefix . ltrim($candidateHref, '/');
    return $zip->locateName($rawPath) !== false ? $rawPath : null;
}

/**
 * PNG row predictor unfiltering (ISO 32000 §7.4.4.4) used by PDF FlateDecode XRef streams.
 */
function pdfDecodePngPredictedRows(string $data, int $columns, int $bytesPerPixel = 1): string {
    $rowLen = 1 + ($columns * $bytesPerPixel);
    $total  = strlen($data);
    if ($rowLen <= 1 || $total < $rowLen) {
        return $data;
    }

    $out     = '';
    $prevRow = str_repeat("\x00", $columns * $bytesPerPixel);
    $dataLen = $columns * $bytesPerPixel;

    for ($pos = 0; $pos + $rowLen <= $total; $pos += $rowLen) {
        $filter = ord($data[$pos]);
        $cur    = substr($data, $pos + 1, $dataLen);
        $raw    = str_repeat("\x00", $dataLen);

        for ($i = 0; $i < $dataLen; $i++) {
            $x      = ord($cur[$i]);
            $left   = ($i >= $bytesPerPixel) ? ord($raw[$i - $bytesPerPixel]) : 0;
            $up     = ord($prevRow[$i]);
            $upLeft = ($i >= $bytesPerPixel) ? ord($prevRow[$i - $bytesPerPixel]) : 0;

            switch ($filter) {
                case 0: // None
                    $val = $x;
                    break;
                case 1: // Sub
                    $val = ($x + $left) & 0xFF;
                    break;
                case 2: // Up
                    $val = ($x + $up) & 0xFF;
                    break;
                case 3: // Average
                    $val = ($x + (($left + $up) >> 1)) & 0xFF;
                    break;
                case 4: // Paeth
                    $p  = $left + $up - $upLeft;
                    $pa = abs($p - $left);
                    $pb = abs($p - $up);
                    $pc = abs($p - $upLeft);
                    $pr = ($pa <= $pb && $pa <= $pc) ? $left : (($pb <= $pc) ? $up : $upLeft);
                    $val = ($x + $pr) & 0xFF;
                    break;
                default:
                    $val = $x;
            }
            $raw[$i] = chr($val);
        }

        $out     .= $raw;
        $prevRow = $raw;
    }

    return $out;
}

/**
 * Unpack big-endian unsigned integer of 1..8 bytes.
 */
function pdfUnpackUint(string $bytes, int $offset, int $len): int {
    $val = 0;
    for ($i = 0; $i < $len; $i++) {
        $val = ($val << 8) | ord($bytes[$offset + $i]);
    }
    return $val;
}

/**
 * Look up an object number in a single classic or XRef stream section.
 */
function pdfLookupInSection($fh, int $fileSize, array $section, int $targetObjNum): ?array {
    if ($section['type'] === 'classic') {
        $lines = preg_split('/\r\n|\n|\r/', trim($section['rawXref']));
        $count = count($lines);
        $i     = 0;
        while ($i < $count) {
            $line = trim($lines[$i]);
            if (preg_match('/^(\d+)\s+(\d+)$/', $line, $hm)) {
                $startObj = (int) $hm[1];
                $numObjs  = (int) $hm[2];
                $i++;
                if ($targetObjNum >= $startObj && $targetObjNum < ($startObj + $numObjs)) {
                    $idx = $i + ($targetObjNum - $startObj);
                    if (isset($lines[$idx]) && preg_match('/^(\d{10})\s+(\d{5})\s+([nf])/', trim($lines[$idx]), $em)) {
                        if ($em[3] === 'n') {
                            return ['type' => 1, 'offset' => (int) $em[1]];
                        }
                        return null;
                    }
                }
                $i += $numObjs;
            } else {
                $i++;
            }
        }
        return null;
    }

    // /Type /XRef binary stream lookup
    $dict = $section['dictText'];
    if (!preg_match('/\/W\s*\[\s*(\d+)\s+(\d+)\s+(\d+)\s*\]/', $dict, $wm)) {
        return null;
    }
    $w0 = (int) $wm[1];
    $w1 = (int) $wm[2];
    $w2 = (int) $wm[3];
    $entrySize = $w0 + $w1 + $w2;
    if ($entrySize <= 0 || !preg_match('/\/Length\s+(\d+)/', $dict, $lm)) {
        return null;
    }
    $streamLen = (int) $lm[1];
    if ($streamLen <= 0 || $streamLen > 16777216) {
        return null;
    }

    $size = preg_match('/\/Size\s+(\d+)/', $dict, $sm) ? (int) $sm[1] : 0;
    $indexPairs = [0, $size];
    if (preg_match('/\/Index\s*\[([^\]]+)\]/', $dict, $im) && preg_match_all('/\d+/', $im[1], $nums)) {
        $indexPairs = array_map('intval', $nums[0]);
    }

    // Check if targetObjNum falls inside any /Index subsection before reading stream
    $foundPosInStream = -1;
    $runningEntries   = 0;
    for ($p = 0; $p + 1 < count($indexPairs); $p += 2) {
        $subStart = $indexPairs[$p];
        $subCount = $indexPairs[$p + 1];
        if ($targetObjNum >= $subStart && $targetObjNum < ($subStart + $subCount)) {
            $foundPosInStream = $runningEntries + ($targetObjNum - $subStart);
            break;
        }
        $runningEntries += $subCount;
    }
    if ($foundPosInStream < 0) {
        return null;
    }

    fseek($fh, $section['streamStart']);
    $hdrChunk = fread($fh, 64);
    if ($hdrChunk === false || !preg_match('/^stream(?:\r\n|\n|\r)/', $hdrChunk, $eolM)) {
        return null;
    }
    $dataStart = $section['streamStart'] + strlen($eolM[0]);
    if ($dataStart + $streamLen > $fileSize) {
        return null;
    }
    fseek($fh, $dataStart);
    $rawStream = fread($fh, $streamLen);
    if ($rawStream === false || strlen($rawStream) < $streamLen) {
        return null;
    }

    if (stripos($dict, '/FlateDecode') !== false) {
        $uncomp = @gzuncompress($rawStream);
        if ($uncomp === false) {
            $uncomp = @gzinflate($rawStream);
        }
        if ($uncomp === false) {
            return null;
        }
        $rawStream = $uncomp;
    }

    if (preg_match('/\/Predictor\s+(\d+)/', $dict, $pm) && (int) $pm[1] >= 10) {
        $cols   = preg_match('/\/Columns\s+(\d+)/', $dict, $cm) ? (int) $cm[1] : $entrySize;
        $colors = preg_match('/\/Colors\s+(\d+)/', $dict, $clm) ? (int) $clm[1] : 1;
        $bpc    = preg_match('/\/BitsPerComponent\s+(\d+)/', $dict, $bm) ? (int) $bm[1] : 8;
        $bpp    = max(1, (int) ceil(($colors * $bpc) / 8));
        $rawStream = pdfDecodePngPredictedRows($rawStream, $cols, $bpp);
    }

    $byteOffset = $foundPosInStream * $entrySize;
    if ($byteOffset + $entrySize > strlen($rawStream)) {
        return null;
    }

    $type   = ($w0 > 0) ? pdfUnpackUint($rawStream, $byteOffset, $w0) : 1;
    $field2 = ($w1 > 0) ? pdfUnpackUint($rawStream, $byteOffset + $w0, $w1) : 0;
    $field3 = ($w2 > 0) ? pdfUnpackUint($rawStream, $byteOffset + $w0 + $w1, $w2) : 0;

    if ($type === 1) {
        return ['type' => 1, 'offset' => $field2];
    }
    if ($type === 2) {
        return ['type' => 2, 'stmObjNum' => $field2, 'indexInStm' => $field3];
    }
    return null;
}

/**
 * Extract and optionally decrypt + FlateDecode-decompress a PDF object's `stream ... endstream` body.
 */
function pdfDecodeStreamPayload(string $objRaw, ?string $dictText = null, ?array $decryptSpec = null): ?string {
    $dict = $dictText ?? pdfExtractFirstDictionary($objRaw);
    $dictEnd = ($dict !== '') ? (strpos($objRaw, $dict) + strlen($dict)) : 0;
    $streamPos = strpos($objRaw, 'stream', $dictEnd);
    if ($streamPos === false) {
        $streamPos = strpos($objRaw, 'stream');
    }
    if ($streamPos === false) {
        return null;
    }

    $afterStream = substr($objRaw, $streamPos);
    if (!preg_match('/^stream(\r\n|\n|\r)(.*)$/s', $afterStream, $sm)) {
        return null;
    }

    $rawBody = $sm[2];
    if ($dict !== '' && preg_match('/\/Length\s+(\d+)\b(?!\s+\d+\s+R)/', $dict, $lm)) {
        $declLen = (int) $lm[1];
        if (strlen($rawBody) >= $declLen) {
            $bin = substr($rawBody, 0, $declLen);
        } else {
            $bin = $rawBody;
        }
    } else {
        $bin = $rawBody;
        $endStm = strrpos($bin, 'endstream');
        if ($endStm !== false) {
            $bin = rtrim(substr($bin, 0, $endStm), "\r\n");
        }
    }

    if ($decryptSpec !== null && !empty($decryptSpec['file_key']) && ($decryptSpec['method'] ?? 'none') !== 'none') {
        $bin = pdfCryptBytes(
            $bin,
            (string) $decryptSpec['file_key'],
            (int) ($decryptSpec['obj_num'] ?? 0),
            (int) ($decryptSpec['gen_num'] ?? 0),
            (string) $decryptSpec['method'],
            true
        );
    }

    if ($dict !== '' && stripos($dict, '/FlateDecode') !== false) {
        $dec = @gzuncompress($bin);
        if ($dec === false) {
            $dec = @gzinflate($bin);
        }
        if ($dec === false) {
            return null;
        }
        $bin = $dec;
    }
    return $bin;
}

/**
 * Resolve PDF object body and provenance (`raw`, `objNum`, `genNum`, `inObjStm`), supporting streams > 64KB and encrypted /ObjStm.
 */
function pdfReadObjectDetail($fh, int $fileSize, array $sections, int $targetObjNum, ?array $secCtx = null, int $depth = 0): ?array {
    if ($depth > 4 || $targetObjNum <= 0) {
        return null;
    }

    $loc = null;
    foreach ($sections as $sec) {
        $loc = pdfLookupInSection($fh, $fileSize, $sec, $targetObjNum);
        if ($loc !== null) {
            break;
        }
    }
    if ($loc === null) {
        return null;
    }

    if ($loc['type'] === 1) {
        fseek($fh, $loc['offset']);
        $chunk = fread($fh, 65536);
        if ($chunk === false || !preg_match('/^\s*(\d+)\s+(\d+)\s+obj\b(.*)$/s', $chunk, $om)) {
            return null;
        }

        $parsedObjNum = (int) $om[1];
        $parsedGenNum = (int) $om[2];
        $body         = $om[3];

        $dict = pdfExtractFirstDictionary($body);
        $dictEnd = ($dict !== '') ? (strpos($body, $dict) + strlen($dict)) : 0;
        $streamPos = strpos($body, 'stream', $dictEnd);
        $minSearchPos = 0;

        if ($streamPos !== false && $dict !== '' && preg_match('/\/Length\s+(\d+)\b(?!\s+\d+\s+R)/', $dict, $lm)) {
            $declLen = (int) $lm[1];
            if ($declLen > 0 && $declLen <= 8388608) {
                $minSearchPos = $streamPos + 8 + $declLen;
                $targetLen    = $minSearchPos + 64;
                while (!feof($fh) && strlen($body) < $targetLen) {
                    $more = fread($fh, min(262144, $targetLen - strlen($body)));
                    if ($more === false || $more === '') {
                        break;
                    }
                    $body .= $more;
                }
            }
        } elseif ($minSearchPos === 0 && strpos($body, 'endobj') === false) {
            while (!feof($fh) && strlen($body) < 2097152) {
                $more = fread($fh, 65536);
                if ($more === false || $more === '') {
                    break;
                }
                $body .= $more;
                if (strpos($body, 'endobj') !== false) {
                    break;
                }
            }
        }

        $endPos = ($minSearchPos > 0 && $minSearchPos < strlen($body))
            ? strpos($body, 'endobj', $minSearchPos)
            : strpos($body, 'endobj');
        if ($endPos !== false) {
            $body = substr($body, 0, $endPos);
        }

        return [
            'raw'      => $body,
            'objNum'   => $parsedObjNum > 0 ? $parsedObjNum : $targetObjNum,
            'genNum'   => $parsedGenNum,
            'inObjStm' => false,
        ];
    }

    // Type 2: Decrypt (if encrypted) and decompress parent /ObjStm
    $stmDetail = pdfReadObjectDetail($fh, $fileSize, $sections, (int) $loc['stmObjNum'], $secCtx, $depth + 1);
    if ($stmDetail === null) {
        return null;
    }
    $stmDict = pdfExtractFirstDictionary($stmDetail['raw']);
    if (!preg_match('/\/First\s+(\d+)/', $stmDict, $fm) || !preg_match('/\/N\s+(\d+)/', $stmDict, $nm)) {
        return null;
    }
    $first = (int) $fm[1];
    $n     = (int) $nm[1];

    $decryptSpec = null;
    if ($secCtx && !empty($secCtx['is_owner_only']) && ($secCtx['stm_crypt'] ?? 'none') !== 'none' && empty($stmDetail['inObjStm'])) {
        $decryptSpec = [
            'file_key' => $secCtx['file_key'],
            'obj_num'  => $stmDetail['objNum'],
            'gen_num'  => $stmDetail['genNum'],
            'method'   => $secCtx['stm_crypt'],
        ];
    }

    $bin = pdfDecodeStreamPayload($stmDetail['raw'], $stmDict, $decryptSpec);
    if ($bin === null) {
        return null;
    }

    $header = substr($bin, 0, $first);
    $body   = substr($bin, $first);
    if (!preg_match_all('/\d+/', $header, $hm) || count($hm[0]) < ($n * 2)) {
        return null;
    }
    $pairs = array_map('intval', $hm[0]);

    for ($i = 0; $i < $n; $i++) {
        $objN = $pairs[$i * 2];
        $rel  = $pairs[$i * 2 + 1];
        if ($objN === $targetObjNum) {
            $nextRel = ($i + 1 < $n) ? $pairs[($i + 1) * 2 + 1] : strlen($body);
            return [
                'raw'      => substr($body, $rel, max(0, $nextRel - $rel)),
                'objNum'   => $targetObjNum,
                'genNum'   => 0,
                'inObjStm' => true,
            ];
        }
    }

    return null;
}

/**
 * Resolve and return raw dictionary/object body text for a PDF object number (follows /ObjStm if Type 2).
 */
function pdfReadObjectRaw($fh, int $fileSize, array $sections, int $targetObjNum, int $depth = 0): ?string {
    $detail = pdfReadObjectDetail($fh, $fileSize, $sections, $targetObjNum, null, $depth);
    return $detail !== null ? $detail['raw'] : null;
}

/**
 * Decode raw binary bytes from a PDF literal `(...)` or hex `<...>` string token without UTF-8 transcoding.
 */
function pdfDecodeTokenBytes(string $rawToken): string {
    $rawToken = trim($rawToken);
    if ($rawToken === '' || $rawToken === '()' || $rawToken === '<>') {
        return '';
    }

    if ($rawToken[0] === '(' && substr($rawToken, -1) === ')') {
        $inner = substr($rawToken, 1, -1);
        $len   = strlen($inner);
        $bytes = '';
        for ($i = 0; $i < $len; $i++) {
            $ch = $inner[$i];
            if ($ch !== '\\') {
                $bytes .= $ch;
                continue;
            }
            $i++;
            if ($i >= $len) {
                break;
            }
            $esc = $inner[$i];
            if ($esc === 'n') {
                $bytes .= "\n";
            } elseif ($esc === 'r') {
                $bytes .= "\r";
            } elseif ($esc === 't') {
                $bytes .= "\t";
            } elseif ($esc === 'b') {
                $bytes .= "\x08";
            } elseif ($esc === 'f') {
                $bytes .= "\x0C";
            } elseif ($esc === "\n") {
                // Escaped newline continuation
            } elseif ($esc === "\r") {
                if ($i + 1 < $len && $inner[$i + 1] === "\n") {
                    $i++;
                }
            } elseif ($esc >= '0' && $esc <= '7') {
                $oct = $esc;
                if ($i + 1 < $len && $inner[$i + 1] >= '0' && $inner[$i + 1] <= '7') {
                    $oct .= $inner[++$i];
                    if ($i + 1 < $len && $inner[$i + 1] >= '0' && $inner[$i + 1] <= '7') {
                        $oct .= $inner[++$i];
                    }
                }
                $bytes .= chr(octdec($oct) & 0xFF);
            } else {
                $bytes .= $esc;
            }
        }
        return $bytes;
    }

    if ($rawToken[0] === '<' && substr($rawToken, -1) === '>') {
        $hex = preg_replace('/\s+/', '', substr($rawToken, 1, -1));
        if ($hex === '') {
            return '';
        }
        if (strlen($hex) % 2 === 1) {
            $hex .= '0';
        }
        $decoded = @hex2bin($hex);
        return $decoded !== false ? $decoded : '';
    }

    return $rawToken;
}

/**
 * Convert decoded PDF string raw bytes (UTF-16BE, UTF-16LE, UTF-8, or PDFDocEncoding) into UTF-8.
 */
function pdfBytesToUtf8(string $bytes): string {
    if ($bytes === '') {
        return '';
    }
    if (strncmp($bytes, "\xFE\xFF", 2) === 0) {
        return trim(str_replace("\xEF\xBB\xBF", '', mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE')));
    }
    if (strncmp($bytes, "\xFF\xFE", 2) === 0) {
        return trim(str_replace("\xEF\xBB\xBF", '', mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16LE')));
    }
    if (mb_check_encoding($bytes, 'UTF-8')) {
        return trim(str_replace("\xEF\xBB\xBF", '', $bytes));
    }

    // ISO 32000-1 Annex D.2 PDFDocEncoding table for bytes 0x80..0xA0 (0xA1..0xFF match ISO-8859-1)
    static $pdfDocExt = [
        0x80 => "\u{2022}", 0x81 => "\u{2020}", 0x82 => "\u{2021}", 0x83 => "\u{2026}",
        0x84 => "\u{2014}", 0x85 => "\u{2013}", 0x86 => "\u{0192}", 0x87 => "\u{2044}",
        0x88 => "\u{2039}", 0x89 => "\u{203A}", 0x8A => "\u{2212}", 0x8B => "\u{2030}",
        0x8C => "\u{201E}", 0x8D => "\u{201C}", 0x8E => "\u{201D}", 0x8F => "\u{2018}",
        0x90 => "\u{2019}", 0x91 => "\u{201A}", 0x92 => "\u{2122}", 0x93 => "\u{FB01}",
        0x94 => "\u{FB02}", 0x95 => "\u{0141}", 0x96 => "\u{0152}", 0x97 => "\u{0160}",
        0x98 => "\u{0178}", 0x99 => "\u{017D}", 0x9A => "\u{0131}", 0x9B => "\u{0142}",
        0x9C => "\u{0153}", 0x9D => "\u{0161}", 0x9E => "\u{017E}", 0x9F => '',
        0xA0 => "\u{20AC}",
    ];
    $out = '';
    $len = strlen($bytes);
    for ($i = 0; $i < $len; $i++) {
        $b = ord($bytes[$i]);
        if ($b < 0x80) {
            $out .= $bytes[$i];
        } elseif (isset($pdfDocExt[$b])) {
            $out .= $pdfDocExt[$b];
        } else {
            $out .= mb_convert_encoding($bytes[$i], 'UTF-8', 'ISO-8859-1');
        }
    }
    return trim(str_replace("\xEF\xBB\xBF", '', $out));
}

/**
 * Decode a PDF literal `(...)` or hex `<...>` string into UTF-8.
 */
function pdfDecodeString(string $rawToken): string {
    return pdfBytesToUtf8(pdfDecodeTokenBytes($rawToken));
}

/**
 * Tokenize top-level `/Key Value` entries inside a PDF dictionary (handling strings, nested dicts, arrays, refs, atoms).
 */
function pdfParseDictTokens(string $dictText): array {
    $out = [];
    $len = strlen($dictText);
    $i   = 0;

    while ($i < $len) {
        if ($dictText[$i] === '<' && $i + 1 < $len && $dictText[$i + 1] === '<') {
            $i += 2;
            continue;
        }
        if ($dictText[$i] === '>' && $i + 1 < $len && $dictText[$i + 1] === '>') {
            break;
        }
        if ($dictText[$i] !== '/') {
            $i++;
            continue;
        }
        if (!preg_match('/\G\/([A-Za-z0-9_.\-]+)/', $dictText, $km, 0, $i)) {
            $i++;
            continue;
        }
        $key = $km[1];
        $i += strlen($km[0]);
        while ($i < $len && ctype_space($dictText[$i])) {
            $i++;
        }
        if ($i >= $len) {
            break;
        }

        $ch = $dictText[$i];
        if ($ch === '(') {
            $start = $i;
            $depth = 0;
            for (; $i < $len; $i++) {
                if ($dictText[$i] === '\\') {
                    $i++;
                    continue;
                }
                if ($dictText[$i] === '(') {
                    $depth++;
                } elseif ($dictText[$i] === ')') {
                    $depth--;
                    if ($depth <= 0) {
                        $i++;
                        break;
                    }
                }
            }
            $out[$key] = ['type' => 'str', 'raw' => substr($dictText, $start, $i - $start)];
        } elseif ($ch === '<' && $i + 1 < $len && $dictText[$i + 1] === '<') {
            $sub = pdfExtractFirstDictionary(substr($dictText, $i));
            $out[$key] = ['type' => 'dict', 'raw' => $sub];
            $i += max(2, strlen($sub));
        } elseif ($ch === '<') {
            $end = strpos($dictText, '>', $i + 1);
            if ($end !== false) {
                $out[$key] = ['type' => 'str', 'raw' => substr($dictText, $i, ($end - $i) + 1)];
                $i = $end + 1;
            } else {
                $i++;
            }
        } elseif ($ch === '[') {
            $start = $i;
            $depth = 0;
            for (; $i < $len; $i++) {
                if ($dictText[$i] === '(') {
                    for ($i++; $i < $len; $i++) {
                        if ($dictText[$i] === '\\') {
                            $i++;
                            continue;
                        }
                        if ($dictText[$i] === ')') {
                            break;
                        }
                    }
                    continue;
                }
                if ($dictText[$i] === '[') {
                    $depth++;
                } elseif ($dictText[$i] === ']') {
                    $depth--;
                    if ($depth <= 0) {
                        $i++;
                        break;
                    }
                }
            }
            $out[$key] = ['type' => 'arr', 'raw' => substr($dictText, $start, $i - $start)];
        } elseif (preg_match('/\G(\d+\s+\d+\s+R)\b/', $dictText, $rm, 0, $i)) {
            $out[$key] = ['type' => 'ref', 'raw' => $rm[1]];
            $i += strlen($rm[0]);
        } elseif (preg_match('/\G(\/[A-Za-z0-9_.\-]+|true|false|null|[+-]?\d+(?:\.\d+)?)/', $dictText, $vm, 0, $i)) {
            $out[$key] = ['type' => 'atom', 'raw' => $vm[1]];
            $i += strlen($vm[0]);
        } else {
            $i++;
        }
    }

    return $out;
}

/**
 * Re-encrypt plaintext literal/hex string tokens inside a dictionary promoted from an /ObjStm to top-level.
 */
function pdfReencryptDictStrings(string $dictText, string $fileKey, int $objNum, int $genNum, string $method): string {
    if ($method === 'none' || $fileKey === '' || $dictText === '') {
        return $dictText;
    }

    $len = strlen($dictText);
    $out = '';
    $i   = 0;

    while ($i < $len) {
        $ch = $dictText[$i];
        if ($ch === '<' && $i + 1 < $len && $dictText[$i + 1] === '<') {
            $out .= '<<';
            $i += 2;
            continue;
        }
        if ($ch === '>' && $i + 1 < $len && $dictText[$i + 1] === '>') {
            $out .= '>>';
            $i += 2;
            continue;
        }
        if ($ch === '(') {
            $start = $i;
            $depth = 0;
            for (; $i < $len; $i++) {
                if ($dictText[$i] === '\\') {
                    $i++;
                    continue;
                }
                if ($dictText[$i] === '(') {
                    $depth++;
                } elseif ($dictText[$i] === ')') {
                    $depth--;
                    if ($depth <= 0) {
                        $i++;
                        break;
                    }
                }
            }
            $rawBytes = pdfDecodeTokenBytes(substr($dictText, $start, $i - $start));
            $encBytes = pdfCryptBytes($rawBytes, $fileKey, $objNum, $genNum, $method, false);
            $out     .= '<' . strtoupper(bin2hex($encBytes)) . '>';
            continue;
        }
        if ($ch === '<') {
            $end = strpos($dictText, '>', $i + 1);
            if ($end !== false) {
                $rawBytes = pdfDecodeTokenBytes(substr($dictText, $i, ($end - $i) + 1));
                $encBytes = pdfCryptBytes($rawBytes, $fileKey, $objNum, $genNum, $method, false);
                $out     .= '<' . strtoupper(bin2hex($encBytes)) . '>';
                $i = $end + 1;
                continue;
            }
        }
        $out .= $ch;
        $i++;
    }

    return $out;
}

/**
 * Parse `/Key (value)` and `/Key <hex>` entries inside a PDF /Info dictionary, decrypting when `$decryptSpec` is provided.
 */
function pdfParseInfoDict(string $dictText, ?array $decryptSpec = null): array {
    $entries = [];
    $tokens  = pdfParseDictTokens($dictText);

    foreach ($tokens as $key => $tok) {
        if (($tok['type'] ?? '') !== 'str') {
            continue;
        }
        $bytes = pdfDecodeTokenBytes($tok['raw']);
        if (
            $bytes !== '' &&
            $decryptSpec !== null &&
            !empty($decryptSpec['file_key']) &&
            ($decryptSpec['method'] ?? 'none') !== 'none'
        ) {
            $bytes = pdfCryptBytes(
                $bytes,
                (string) $decryptSpec['file_key'],
                (int) ($decryptSpec['obj_num'] ?? 0),
                (int) ($decryptSpec['gen_num'] ?? 0),
                (string) $decryptSpec['method'],
                true
            );
        }
        $entries[$key] = pdfBytesToUtf8($bytes);
    }

    return $entries;
}

/**
 * Read standard & JHCSC fields from an unlocked or owner-encrypted PDF's /Info object and optional XMP packet.
 */
function readPdfMetadata(string $filePath): array {
    $result = [
        'locked'                 => false,
        'title'                  => null,
        'subject'                => null,
        'campus'                 => null,
        'author'                 => null,
        'publisher'              => null,
        'year_published_edition' => null,
        'language'               => null,
        'isbn'                   => null,
        'tags'                   => null,
        'description'            => null,
        'cover_image'            => null,
        '_raw_info'              => [],
    ];

    if (!is_file($filePath)) {
        return $result;
    }

    $fh = @fopen($filePath, 'rb');
    if (!$fh) {
        return $result;
    }
    clearstatcache(true, $filePath);
    $fileSize = (int) filesize($filePath);
    if ($fileSize <= 0) {
        fclose($fh);
        return $result;
    }
    $sections = pdfReadTrailerChain($fh, $fileSize);
    $secCtx   = pdfGetSecurityContext($fh, $fileSize, $sections);

    if (!empty($secCtx['is_locked'])) {
        fclose($fh);
        $result['locked'] = true;
        return $result;
    }

    $infoEntries = [];
    $infoObjNum  = 0;
    foreach ($sections as $sec) {
        if (preg_match('/\/Info\s+(\d+)\s+\d+\s+R\b/', $sec['dictText'], $im)) {
            $infoObjNum = (int) $im[1];
            break;
        }
    }

    if ($infoObjNum > 0) {
        $infoDetail = pdfReadObjectDetail($fh, $fileSize, $sections, $infoObjNum, $secCtx);
        if ($infoDetail !== null) {
            $infoDict = pdfExtractFirstDictionary($infoDetail['raw']);
            if ($infoDict !== '') {
                $decryptSpec = null;
                if (!empty($secCtx['is_owner_only']) && ($secCtx['str_crypt'] ?? 'none') !== 'none' && empty($infoDetail['inObjStm'])) {
                    $decryptSpec = [
                        'file_key' => $secCtx['file_key'],
                        'obj_num'  => $infoDetail['objNum'],
                        'gen_num'  => $infoDetail['genNum'],
                        'method'   => $secCtx['str_crypt'],
                    ];
                }
                $infoEntries = pdfParseInfoDict($infoDict, $decryptSpec);
            }
        }
    }

    // Read XMP packet (/Root -> /Metadata stream first, then head/tail packet fallback)
    $xmpXml    = pdfExtractXmpXml($fh, $fileSize, $sections, $secCtx);
    $xmpFields = $xmpXml !== '' ? parseXmpMetadataXml($xmpXml) : [];
    fclose($fh);

    $result['_raw_info'] = $infoEntries;

    $infoTitle = trim((string) ($infoEntries['Title'] ?? ''));
    $xmpTitle  = trim((string) ($xmpFields['title'] ?? ''));
    $rawTitle  = isPlausibleBookMetaString($infoTitle, 'title') ? $infoTitle : $xmpTitle;
    if (isPlausibleBookMetaString($rawTitle, 'title')) {
        $result['title'] = mb_substr($rawTitle, 0, 255);
    }

    // Subject stored strictly in /Info /JHCSCSubject & XMP <jhcsc:subject> (separate from topic Keywords/Tags)
    $infoSubject = trim((string) ($infoEntries['JHCSCSubject'] ?? ($infoEntries['CourseSubject'] ?? '')));
    $xmpSubject  = trim((string) ($xmpFields['subject'] ?? ''));
    $rawSubject  = trim(preg_replace('/\s+/', ' ', $infoSubject !== '' ? $infoSubject : $xmpSubject));
    if ($rawSubject !== '') {
        $result['subject'] = mb_substr($rawSubject, 0, 255);
    }

    // Topic Tags stored in /Info /Keywords & XMP <dc:subject> / <pdf:Keywords> / <jhcsc:tags>
    $infoKeywords = trim((string) ($infoEntries['Keywords'] ?? ''));
    $xmpTags      = trim((string) ($xmpFields['tags'] ?? ''));
    $rawTags      = normalizeBookTagsString($infoKeywords !== '' ? $infoKeywords : $xmpTags);
    if ($rawTags !== '') {
        $result['tags'] = $rawTags;
    }

    // Campus stored in PDF /Info /Campus & XMP <jhcsc:campus>
    $infoCampus = trim((string) ($infoEntries['Campus'] ?? ''));
    $xmpCampus  = trim((string) ($xmpFields['campus'] ?? ''));
    $rawCampus  = trim(preg_replace('/\s+/', ' ', $infoCampus !== '' ? $infoCampus : $xmpCampus));
    if ($rawCampus !== '') {
        $result['campus'] = mb_substr($rawCampus, 0, 100);
    }

    $infoAuthor = dedupeRepeatedBookString((string) ($infoEntries['Author'] ?? ''));
    $xmpAuthor  = dedupeRepeatedBookString((string) ($xmpFields['author'] ?? ''));
    $infoValid  = isPlausibleBookMetaString($infoAuthor, 'author');
    $xmpValid   = isPlausibleBookMetaString($xmpAuthor, 'author');
    $chosenAuthor = '';
    if ($infoValid && $xmpValid) {
        // PDF /Info frequently truncates multi-author books to the first author while XMP keeps all co-authors
        $isXmpCoAuthorExpansion = (
            strlen($xmpAuthor) > strlen($infoAuthor) &&
            stripos($xmpAuthor, $infoAuthor) !== false &&
            (strpos($xmpAuthor, ',') !== false || strpos($xmpAuthor, ';') !== false)
        );
        $chosenAuthor = $isXmpCoAuthorExpansion ? $xmpAuthor : $infoAuthor;
    } elseif ($infoValid) {
        $chosenAuthor = $infoAuthor;
    } elseif ($xmpValid) {
        $chosenAuthor = $xmpAuthor;
    }
    if ($chosenAuthor !== '') {
        $result['author'] = mb_substr($chosenAuthor, 0, 255);
    }

    $rawPublisher = '';
    foreach ([$infoEntries['Publisher'] ?? '', $infoEntries['EBX_PUBLISHER'] ?? '', $xmpFields['publisher'] ?? ''] as $pubCand) {
        $pubCand = trim((string) $pubCand);
        if ($pubCand !== '') {
            $rawPublisher = $pubCand;
            break;
        }
    }
    if ($rawPublisher !== '') {
        $result['publisher'] = mb_substr($rawPublisher, 0, 255);
    }

    $rawYearEd = trim((string) ($infoEntries['YearPublishedEdition'] ?? ($xmpFields['year_published_edition'] ?? '')));
    if ($rawYearEd !== '') {
        $result['year_published_edition'] = mb_substr($rawYearEd, 0, 100);
    }

    $rawLang = trim((string) (array_key_exists('Language', $infoEntries) ? $infoEntries['Language'] : ($xmpFields['language'] ?? '')));
    if ($rawLang !== '') {
        $result['language'] = mb_substr($rawLang, 0, 50);
    }

    $rawIsbn = (string) (array_key_exists('ISBN', $infoEntries) ? $infoEntries['ISBN'] : ($xmpFields['isbn'] ?? ''));
    $cleanIsbn = normalizeIsbnString($rawIsbn);
    if ($cleanIsbn !== '') {
        $result['isbn'] = $cleanIsbn;
    }

    $rawDesc = trim((string) (array_key_exists('Subject', $infoEntries) ? $infoEntries['Subject'] : ($xmpFields['description'] ?? '')));
    if ($rawDesc !== '') {
        $result['description'] = normalizeBookDescription($rawDesc);
    }

    return $result;
}

/**
 * Extract an XML chunk (`<x:xmpmeta>` or `<rdf:RDF>`) from a raw string if present.
 */
function pdfSliceXmpMarkup(string $raw): string {
    if (preg_match('/(<x:xmpmeta\b.*?<\/x:xmpmeta>)/s', $raw, $m)) {
        return $m[1];
    }
    if (preg_match('/(<rdf:RDF\b.*?<\/rdf:RDF>)/s', $raw, $m)) {
        return $m[1];
    }
    return '';
}

/**
 * Locate closed XMP metadata XML via Catalog `/Root /Metadata` first, falling back to head/tail scans.
 */
function pdfExtractXmpXml($fh, int $fileSize, array $sections = [], ?array $secCtx = null): string {
    if ($fileSize <= 0) {
        return '';
    }
    if (!empty($sections)) {
        foreach ($sections as $sec) {
            if (preg_match('/\/Root\s+(\d+)\s+\d+\s+R\b/', $sec['dictText'], $rm)) {
                $rootDetail = pdfReadObjectDetail($fh, $fileSize, $sections, (int) $rm[1], $secCtx);
                if ($rootDetail !== null && preg_match('/\/Metadata\s+(\d+)\s+\d+\s+R\b/', $rootDetail['raw'], $mm)) {
                    $metaDetail = pdfReadObjectDetail($fh, $fileSize, $sections, (int) $mm[1], $secCtx);
                    if ($metaDetail !== null) {
                        $metaRaw = $metaDetail['raw'];
                        if (strpos($metaRaw, 'stream') !== false) {
                            $decryptSpec = null;
                            if (
                                $secCtx &&
                                !empty($secCtx['is_owner_only']) &&
                                !empty($secCtx['encrypt_metadata']) &&
                                ($secCtx['stm_crypt'] ?? 'none') !== 'none' &&
                                empty($metaDetail['inObjStm'])
                            ) {
                                $decryptSpec = [
                                    'file_key' => $secCtx['file_key'],
                                    'obj_num'  => $metaDetail['objNum'],
                                    'gen_num'  => $metaDetail['genNum'],
                                    'method'   => $secCtx['stm_crypt'],
                                ];
                            }
                            $payload = pdfDecodeStreamPayload($metaRaw, null, $decryptSpec) ?? $metaRaw;
                            $xml = pdfSliceXmpMarkup($payload);
                            if ($xml === '' && $decryptSpec !== null) {
                                // Fallback for quirky writers that left XMP plaintext despite EncryptMetadata=true
                                $plainFallback = pdfDecodeStreamPayload($metaRaw, null, null);
                                if ($plainFallback !== null) {
                                    $xml = pdfSliceXmpMarkup($plainFallback);
                                }
                            }
                            if ($xml !== '') {
                                return $xml;
                            }
                        } else {
                            $xml = pdfSliceXmpMarkup($metaRaw);
                            if ($xml !== '') {
                                return $xml;
                            }
                        }
                    }
                }
                break;
            }
        }
    }

    $headLen = min($fileSize, 131072);
    fseek($fh, 0);
    $head = fread($fh, $headLen) ?: '';
    $xml  = pdfSliceXmpMarkup($head);
    if ($xml !== '') {
        return $xml;
    }

    if ($fileSize > $headLen) {
        $tailLen = min($fileSize - $headLen, 262144);
        fseek($fh, $fileSize - $tailLen);
        $tail = fread($fh, $tailLen) ?: '';
        $xml  = pdfSliceXmpMarkup($tail);
        if ($xml !== '') {
            return $xml;
        }
    }
    return '';
}

/**
 * Return first non-empty normalized XPath string across candidate queries.
 */
function xmpFirstValue(DOMXPath $xp, array $queries, bool $collapseWhitespace = true): string {
    foreach ($queries as $q) {
        $val = (string) $xp->evaluate("string({$q})");
        $val = $collapseWhitespace ? trim(preg_replace('/\s+/', ' ', $val)) : trim($val);
        if ($val !== '') {
            return $val;
        }
    }
    return '';
}

/**
 * Parse closed XMP XML cleanly via DOMDocument across Dublin Core, PDF/X, PRISM, and JHCSC fields.
 */
function parseXmpMetadataXml(string $xml): array {
    $out = [];
    $dom = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $ok   = $dom->loadXML($xml);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);

    if (!$ok) {
        return $out;
    }
    $xp = new DOMXPath($dom);
    $xp->registerNamespace('dc', EPUB_DC_NS);

    $t = xmpFirstValue($xp, [
        '//*[local-name()="title"]//*[local-name()="li"][1]',
        '//*[local-name()="title"][1]',
        '//*[local-name()="publicationName"][1]',
    ]);
    if ($t !== '') {
        $out['title'] = $t;
    }

    $subjVal = xmpFirstValue($xp, [
        '//*[local-name()="subject"][namespace-uri()="https://jhcsc.edu.ph/ns/ebook/1.0/"][1]',
    ]);
    if ($subjVal !== '') {
        $out['subject'] = mb_substr($subjVal, 0, 255);
    }

    $tagsVal = xmpFirstValue($xp, [
        '//*[local-name()="tags"][namespace-uri()="https://jhcsc.edu.ph/ns/ebook/1.0/"][1]',
    ]);
    if ($tagsVal === '') {
        $tagParts = [];
        foreach ($xp->query('//*[local-name()="subject"]//*[local-name()="li"]') as $sLi) {
            $sv = trim(preg_replace('/\s+/', ' ', $sLi->textContent));
            if ($sv !== '') {
                $tagParts[] = $sv;
            }
        }
        if (!empty($tagParts)) {
            $tagsVal = implode(', ', $tagParts);
        } else {
            $tagsVal = xmpFirstValue($xp, [
                '//*[local-name()="subject"][not(namespace-uri()="https://jhcsc.edu.ph/ns/ebook/1.0/")][1]',
                '//*[local-name()="Keywords"][1]',
            ]);
        }
    }
    $cleanXmpTags = normalizeBookTagsString($tagsVal);
    if ($cleanXmpTags !== '') {
        $out['tags'] = $cleanXmpTags;
    }

    $campusVal = xmpFirstValue($xp, [
        '//*[local-name()="campus"][namespace-uri()="https://jhcsc.edu.ph/ns/ebook/1.0/"][1]',
        '//*[local-name()="Campus"][1]',
        '//*[local-name()="campus"][1]',
    ]);
    if ($campusVal !== '') {
        $out['campus'] = mb_substr($campusVal, 0, 100);
    }

    $authors = [];
    foreach ($xp->query('//*[local-name()="creator"]//*[local-name()="li"]') as $li) {
        $v = dedupeRepeatedBookString($li->textContent);
        if ($v !== '') {
            $authors[] = $v;
        }
    }
    if (empty($authors)) {
        $directCreator = dedupeRepeatedBookString((string) $xp->evaluate('string(//*[local-name()="creator"][1])'));
        if ($directCreator !== '') {
            $authors[] = $directCreator;
        }
    }
    if (!empty($authors)) {
        $out['author'] = implode(', ', array_unique($authors));
    }

    $d = xmpFirstValue($xp, [
        '//*[local-name()="description"]//*[local-name()="li"][1]',
        '//*[local-name()="description"][1]',
    ], false);
    if ($d !== '') {
        $out['description'] = $d;
    }

    $p = xmpFirstValue($xp, [
        '//*[local-name()="publisher"]//*[local-name()="li"][1]',
        '//*[local-name()="publisher"][1]',
        '//*[local-name()="Publisher"][1]',
    ]);
    if ($p !== '') {
        $out['publisher'] = $p;
    }

    $explicitYearEd = xmpFirstValue($xp, [
        '//*[local-name()="YearPublishedEdition"][1]',
        '//*[local-name()="year_published_edition"][1]',
    ]);
    if ($explicitYearEd !== '') {
        $out['year_published_edition'] = mb_substr($explicitYearEd, 0, 100);
    } else {
        $dateCand = xmpFirstValue($xp, [
            '//*[local-name()="coverDisplayDate"][1]',
            '//*[local-name()="date"]//*[local-name()="li"][1]',
            '//*[local-name()="date"][1]',
        ]);
        $yearStr  = extractYearFromDateString($dateCand);
        $edition  = xmpFirstValue($xp, ['//*[local-name()="edition"][1]']);
        $combined = formatEditionYearPair($yearStr, $edition);
        if ($combined !== '') {
            $out['year_published_edition'] = $combined;
        }
    }

    $l = xmpFirstValue($xp, [
        '//*[local-name()="language"]//*[local-name()="li"][1]',
        '//*[local-name()="language"][1]',
    ]);
    if ($l !== '') {
        $out['language'] = $l;
    }

    $rawXmpIsbn = xmpFirstValue($xp, [
        '//*[local-name()="isbn"]//*[local-name()="li"][1]',
        '//*[local-name()="isbn"][1]',
        '//*[local-name()="ISBN"]//*[local-name()="li"][1]',
        '//*[local-name()="ISBN"][1]',
    ]);
    $cleanXmpIsbn = normalizeIsbnString($rawXmpIsbn);
    if ($cleanXmpIsbn === '') {
        foreach ($xp->query('//*[local-name()="identifier"]//*[local-name()="li"] | //*[local-name()="identifier"]') as $idNode) {
            $rawId = trim((string) $idNode->textContent);
            $cand  = normalizeIsbnString($rawId);
            if ($cand !== '' && (stripos($rawId, 'urn:isbn:') === 0 || isIsbnFormatMatch($cand))) {
                $cleanXmpIsbn = $cand;
                break;
            }
        }
    }
    if ($cleanXmpIsbn !== '') {
        $out['isbn'] = $cleanXmpIsbn;
    }

    return $out;
}

/**
 * Unified metadata reader for both .epub and .pdf files.
 */
function readEbookMetadata(string $filePath, bool $extractCover = false, string $coverKey = '', string $extOverride = '', bool $includeCoverPreview = false): array {
    $ext = $extOverride !== '' ? strtolower($extOverride) : strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
    if ($ext === 'epub') {
        return readEpubMetadata($filePath, $extractCover, $coverKey, $includeCoverPreview);
    }
    if ($ext === 'pdf') {
        return readPdfMetadata($filePath);
    }
    return [
        'locked'                 => false,
        'title'                  => null,
        'subject'                => null,
        'campus'                 => null,
        'author'                 => null,
        'publisher'              => null,
        'year_published_edition' => null,
        'language'               => null,
        'isbn'                   => null,
        'tags'                   => null,
        'description'            => null,
        'cover_image'            => null,
        'cover_preview'          => null,
    ];
}

/**
 * Convert a UTF-8 PHP string into raw PDF string bytes (ASCII or UTF-16BE with BOM).
 */
function pdfEncodeStringBytes(string $value): string {
    if ($value === '') {
        return '';
    }
    if (preg_match('/^[\x20-\x7E\r\n\t]*$/', $value)) {
        return $value;
    }
    return "\xFE\xFF" . mb_convert_encoding($value, 'UTF-16BE', 'UTF-8');
}

/**
 * Encode a UTF-8 PHP string as a PDF literal string (ASCII) or UTF-16BE BOM hex string.
 */
function pdfEncodeStringValue(string $value): string {
    if ($value === '') {
        return '()';
    }
    if (preg_match('/^[\x20-\x7E\r\n\t]*$/', $value)) {
        $escaped = str_replace(
            ['\\', '(', ')', "\r", "\n", "\t"],
            ['\\\\', '\\(', '\\)', '\\r', '\\n', '\\t'],
            $value
        );
        return '(' . $escaped . ')';
    }
    $utf16 = mb_convert_encoding($value, 'UTF-16BE', 'UTF-8');
    return '<FEFF' . strtoupper(bin2hex($utf16)) . '>';
}

/**
 * Encode and encrypt a UTF-8 PHP string as a PDF hex `<...>` token for an indirect `/Info` object.
 */
function pdfEncodeEncryptedString(string $value, string $fileKey, int $objNum, int $genNum, string $method): string {
    $raw = pdfEncodeStringBytes($value);
    if ($raw === '' && $method === 'rc4') {
        return '()';
    }
    $cipher = pdfCryptBytes($raw, $fileKey, $objNum, $genNum, $method, false);
    return '<' . strtoupper(bin2hex($cipher)) . '>';
}

/**
 * Build a UTF-8 XMP XML packet compatible with Acrobat, Calibre, and JHCSC metadata readers.
 */
function buildPdfXmpPacket(array $meta, array $rawInfo, string $producer): string {
    $esc = static function (string $val): string {
        return htmlspecialchars($val, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    };

    $title     = trim((string) ($meta['title'] ?? ''));
    $subject   = trim((string) ($meta['subject'] ?? ''));
    $campus    = trim((string) ($meta['campus'] ?? ''));
    $author    = trim((string) ($meta['author'] ?? ''));
    $publisher = trim((string) ($meta['publisher'] ?? ''));
    $yearEd    = trim((string) ($meta['year_published_edition'] ?? ''));
    $language  = trim((string) ($meta['language'] ?? ''));
    $isbn      = trim((string) ($meta['isbn'] ?? ''));
    $tags      = normalizeBookTagsString((string) ($meta['tags'] ?? ''));
    $desc      = trim((string) ($meta['description'] ?? ''));
    $modIso    = date('c');

    $creators = [];
    if ($author !== '') {
        if (strpos($author, ';') !== false) {
            foreach (explode(';', $author) as $part) {
                $part = trim($part);
                if ($part !== '') {
                    $creators[] = $part;
                }
            }
        } else {
            $creators[] = $author;
        }
    }

    $xml  = "<?xpacket begin=\"\xEF\xBB\xBF\" id=\"W5M0MpCehiHzreSzNTczkc9d\"?>\n";
    $xml .= "<x:xmpmeta xmlns:x=\"adobe:ns:meta/\" x:xmptk=\"JHCSC E-Books Metadata Sync\">\n";
    $xml .= "  <rdf:RDF xmlns:rdf=\"http://www.w3.org/1999/02/22-rdf-syntax-ns#\">\n";
    $xml .= "    <rdf:Description rdf:about=\"\"\n";
    $xml .= "      xmlns:dc=\"http://purl.org/dc/elements/1.1/\"\n";
    $xml .= "      xmlns:xmp=\"http://ns.adobe.com/xap/1.0/\"\n";
    $xml .= "      xmlns:pdf=\"http://ns.adobe.com/pdf/1.3/\"\n";
    $xml .= "      xmlns:pdfx=\"http://ns.adobe.com/pdfx/1.3/\"\n";
    $xml .= "      xmlns:prism=\"http://prismstandard.org/namespaces/basic/2.0/\"\n";
    $xml .= "      xmlns:jhcsc=\"https://jhcsc.edu.ph/ns/ebook/1.0/\">\n";
    $xml .= "      <dc:format>application/pdf</dc:format>\n";

    if ($title !== '') {
        $xml .= "      <dc:title><rdf:Alt><rdf:li xml:lang=\"x-default\">" . $esc($title) . "</rdf:li></rdf:Alt></dc:title>\n";
    }
    if (!empty($creators)) {
        $xml .= "      <dc:creator><rdf:Seq>";
        foreach ($creators as $cr) {
            $xml .= "<rdf:li>" . $esc($cr) . "</rdf:li>";
        }
        $xml .= "</rdf:Seq></dc:creator>\n";
    }
    if ($desc !== '') {
        $xml .= "      <dc:description><rdf:Alt><rdf:li xml:lang=\"x-default\">" . $esc($desc) . "</rdf:li></rdf:Alt></dc:description>\n";
    }
    if ($publisher !== '') {
        $xml .= "      <dc:publisher><rdf:Bag><rdf:li>" . $esc($publisher) . "</rdf:li></rdf:Bag></dc:publisher>\n";
    }
    if ($yearEd !== '') {
        if (preg_match('/\b(1[89]\d{2}|20\d{2})\b/', $yearEd, $ym)) {
            $xml .= "      <dc:date><rdf:Seq><rdf:li>" . $esc($ym[1]) . "</rdf:li></rdf:Seq></dc:date>\n";
        }
        $xml .= "      <jhcsc:year_published_edition>" . $esc($yearEd) . "</jhcsc:year_published_edition>\n";
    }
    if ($language !== '') {
        $xml .= "      <dc:language><rdf:Bag><rdf:li>" . $esc($language) . "</rdf:li></rdf:Bag></dc:language>\n";
    }
    if ($isbn !== '') {
        $xml .= "      <prism:isbn>" . $esc($isbn) . "</prism:isbn>\n";
        $xml .= "      <pdfx:ISBN>" . $esc($isbn) . "</pdfx:ISBN>\n";
        $xml .= "      <jhcsc:isbn>" . $esc($isbn) . "</jhcsc:isbn>\n";
    }
    if ($producer !== '') {
        $xml .= "      <pdf:Producer>" . $esc($producer) . "</pdf:Producer>\n";
    }
    if ($tags !== '') {
        $tagList = array_filter(array_map('trim', explode(',', $tags)), static function (string $t): bool {
            return $t !== '';
        });
        if (!empty($tagList)) {
            $xml .= "      <dc:subject><rdf:Bag>";
            foreach ($tagList as $tl) {
                $xml .= "<rdf:li>" . $esc($tl) . "</rdf:li>";
            }
            $xml .= "</rdf:Bag></dc:subject>\n";
        }
        $xml .= "      <pdf:Keywords>" . $esc($tags) . "</pdf:Keywords>\n";
        $xml .= "      <jhcsc:tags>" . $esc($tags) . "</jhcsc:tags>\n";
    }
    if ($subject !== '') {
        $xml .= "      <jhcsc:subject>" . $esc($subject) . "</jhcsc:subject>\n";
    }
    if ($campus !== '') {
        $xml .= "      <jhcsc:campus>" . $esc($campus) . "</jhcsc:campus>\n";
    }
    $xml .= "      <xmp:ModifyDate>{$esc($modIso)}</xmp:ModifyDate>\n";
    $xml .= "      <xmp:MetadataDate>{$esc($modIso)}</xmp:MetadataDate>\n";
    $xml .= "    </rdf:Description>\n";
    $xml .= "  </rdf:RDF>\n";
    $xml .= "</x:xmpmeta>\n";
    $xml .= "<?xpacket end=\"w\"?>";

    return $xml;
}

/**
 * Reliable writability check for both local paths and remote Windows SMB/UNC NAS shares.
 * On Windows PHP, `is_writable()` often returns false on Linux Samba shares due to
 * Windows ACL/SID mismatch even when the file is actually writable via `fopen(..., 'r+b')`.
 */
function isNasFileWritable(string $filePath): bool {
    if (is_writable($filePath)) {
        return true;
    }
    $fh = @fopen($filePath, 'r+b');
    if ($fh !== false) {
        fclose($fh);
        return true;
    }
    return false;
}

/**
 * Update metadata inside an unlocked or owner-encrypted PDF using a fast, non-destructive ISO 32000 incremental update.
 * Updates `/Info` AND `/Root /Metadata` XMP packet cleanly on classic xref and /Type /XRef PDFs while preserving owner encryption.
 */
function writePdfMetadata(string $filePath, array $meta): array {
    if (!is_file($filePath)) {
        return ['ok' => false, 'locked' => false, 'message' => 'PDF file not found on NAS storage.'];
    }
    if (!isNasFileWritable($filePath)) {
        return ['ok' => false, 'locked' => false, 'message' => 'PDF file on NAS is read-only and cannot be modified.'];
    }

    // Check open-password lock & preserve CreationDate / Creator / Producer from original /Info
    $existing = readPdfMetadata($filePath);
    if (!empty($existing['locked'])) {
        return ['ok' => false, 'locked' => true, 'message' => 'This PDF requires a password and is not accepted right now.'];
    }
    $rawInfo = $existing['_raw_info'] ?? [];

    $fh = @fopen($filePath, 'r+b');
    if (!$fh) {
        return ['ok' => false, 'locked' => false, 'message' => 'Unable to open PDF file for writing.'];
    }
    if (!flock($fh, LOCK_EX)) {
        fclose($fh);
        return ['ok' => false, 'locked' => false, 'message' => 'Could not acquire file lock on PDF.'];
    }

    clearstatcache(true, $filePath);
    $fileSize = (int) filesize($filePath);
    if ($fileSize <= 0) {
        flock($fh, LOCK_UN);
        fclose($fh);
        return ['ok' => false, 'locked' => false, 'message' => 'PDF file is empty.'];
    }
    $sections = pdfReadTrailerChain($fh, $fileSize);
    if (empty($sections)) {
        flock($fh, LOCK_UN);
        fclose($fh);
        return ['ok' => false, 'locked' => false, 'message' => 'Unable to locate active PDF trailer for metadata update.'];
    }

    $secCtx = pdfGetSecurityContext($fh, $fileSize, $sections);
    if (!empty($secCtx['is_locked'])) {
        flock($fh, LOCK_UN);
        fclose($fh);
        return ['ok' => false, 'locked' => true, 'message' => 'This PDF requires a password and is not accepted right now.'];
    }

    $topSec       = $sections[0];
    $oldStartXref = $topSec['offset'];

    $rootRef    = '';
    $rootObjNum = 0;
    $rootGen    = 0;
    $maxSize    = 0;
    $encObjNum  = 0;
    $oldInfoNum = 0;

    foreach ($sections as $sec) {
        $dt = (string) ($sec['dictText'] ?? '');
        if ($rootRef === '' && preg_match('/\/Root\s+((\d+)\s+(\d+)\s+R)\b/', $dt, $rm)) {
            $rootRef    = $rm[1];
            $rootObjNum = (int) $rm[2];
            $rootGen    = (int) $rm[3];
        }
        if (preg_match('/\/Size\s+(\d+)\b/', $dt, $sm)) {
            $maxSize = max($maxSize, (int) $sm[1]);
        }
        if ($encObjNum === 0 && preg_match('/\/Encrypt\s+(\d+)\s+\d+\s+R\b/', $dt, $em)) {
            $encObjNum = (int) $em[1];
        }
        if ($oldInfoNum === 0 && preg_match('/\/Info\s+(\d+)\s+\d+\s+R\b/', $dt, $im)) {
            $oldInfoNum = (int) $im[1];
        }
    }

    if ($rootRef === '' || $maxSize <= 0) {
        flock($fh, LOCK_UN);
        fclose($fh);
        return ['ok' => false, 'locked' => false, 'message' => 'Unsupported PDF trailer structure (missing /Root or /Size).'];
    }

    $idClause  = (string) ($secCtx['id_clause'] ?? '');
    $encClause = (string) ($secCtx['encrypt_clause'] ?? '');
    $isOwnerEnc = !empty($secCtx['is_owner_only']);
    $fileKey    = (string) ($secCtx['file_key'] ?? '');
    $strCrypt   = (string) ($secCtx['str_crypt'] ?? 'none');
    $stmCrypt   = (string) ($secCtx['stm_crypt'] ?? 'none');
    $encMeta    = !empty($secCtx['encrypt_metadata']);

    // Build replacement /Info dictionary entries (write explicit empty values for cleared fields so XMP fallback cannot resurrect them)
    $infoPairs = [
        'Title'                => trim((string) ($meta['title'] ?? '')),
        'Author'               => trim((string) ($meta['author'] ?? '')),
        'Subject'              => trim((string) ($meta['description'] ?? '')),
        'Keywords'             => normalizeBookTagsString((string) ($meta['tags'] ?? '')),
        'JHCSCSubject'         => trim((string) ($meta['subject'] ?? '')),
        'Campus'               => trim((string) ($meta['campus'] ?? '')),
        'Publisher'            => trim((string) ($meta['publisher'] ?? '')),
        'YearPublishedEdition' => trim((string) ($meta['year_published_edition'] ?? '')),
        'Language'             => trim((string) ($meta['language'] ?? '')),
        'ISBN'                 => trim((string) ($meta['isbn'] ?? '')),
    ];

    foreach (['CreationDate', 'Creator'] as $keepKey) {
        if (!empty($rawInfo[$keepKey])) {
            $infoPairs[$keepKey] = $rawInfo[$keepKey];
        }
    }
    $infoPairs['Producer'] = !empty($rawInfo['Producer']) ? $rawInfo['Producer'] : 'JHCSC E-Books Library';
    $infoPairs['ModDate']  = 'D:' . date('YmdHis') . "+08'00'";

    // Ensure new object IDs never collide with legacy trailers whose /Encrypt or /Info exceeded /Size
    $newInfoId = max($maxSize, $rootObjNum + 1, $encObjNum + 1, $oldInfoNum + 1);

    $dictBody = '<<';
    foreach ($infoPairs as $k => $v) {
        $encodedVal = ($isOwnerEnc && $strCrypt !== 'none')
            ? pdfEncodeEncryptedString($v, $fileKey, $newInfoId, 0, $strCrypt)
            : pdfEncodeStringValue($v);
        $dictBody .= '/' . $k . $encodedVal;
    }
    $dictBody .= '>>';

    // Prepare updated /Root catalog + XMP stream when /Root dictionary can be parsed cleanly
    $newRootDict   = '';
    $rootDetail    = null;
    if ($rootObjNum > 0) {
        $rootDetail = pdfReadObjectDetail($fh, $fileSize, $sections, $rootObjNum, $secCtx);
        if ($rootDetail !== null) {
            $parsedRoot = pdfExtractFirstDictionary($rootDetail['raw']);
            if ($parsedRoot !== '' && strpos($parsedRoot, '<<') === 0 && substr($parsedRoot, -2) === '>>') {
                $newRootDict = $parsedRoot;
            }
        }
    }

    // Ensure incremental append starts on a fresh line boundary
    fseek($fh, max(0, $fileSize - 1));
    $lastByte = $fileSize > 0 ? fread($fh, 1) : "\n";
    $prefixNl = ($lastByte === "\n" || $lastByte === "\r") ? '' : "\n";

    $infoOffset = $fileSize + strlen($prefixNl);
    $infoObjStr = $newInfoId . " 0 obj\n" . $dictBody . "\nendobj\n";

    $updatedObjects = [
        $newInfoId => ['offset' => $infoOffset, 'gen' => 0],
    ];
    $appendedObjsStr = $infoObjStr;
    $nextNewId       = $newInfoId + 1;

    if ($newRootDict !== '') {
        $xmpObjId  = $nextNewId++;
        $xmpPacket = buildPdfXmpPacket($meta, $rawInfo, $infoPairs['Producer']);
        $xmpBytes  = ($isOwnerEnc && $encMeta && $stmCrypt !== 'none')
            ? pdfCryptBytes($xmpPacket, $fileKey, $xmpObjId, 0, $stmCrypt, false)
            : $xmpPacket;
        $xmpLen    = strlen($xmpBytes);
        $xmpOffset = $infoOffset + strlen($appendedObjsStr);
        $xmpObjStr = "{$xmpObjId} 0 obj\n<< /Type /Metadata /Subtype /XML /Length {$xmpLen} >>\nstream\n{$xmpBytes}\nendstream\nendobj\n";
        $appendedObjsStr .= $xmpObjStr;
        $updatedObjects[$xmpObjId] = ['offset' => $xmpOffset, 'gen' => 0];

        $cleanedRoot = preg_replace('/\/Metadata\s+\d+\s+\d+\s+R\b/', '', $newRootDict);
        if ($isOwnerEnc && $strCrypt !== 'none' && !empty($rootDetail['inObjStm'])) {
            $cleanedRoot = pdfReencryptDictStrings($cleanedRoot, $fileKey, $rootObjNum, $rootGen, $strCrypt);
        }
        $cleanedRoot = trim(substr($cleanedRoot, 0, -2)) . " /Metadata {$xmpObjId} 0 R >>";
        $rootOffset  = $infoOffset + strlen($appendedObjsStr);
        $rootObjStr  = "{$rootObjNum} {$rootGen} obj\n{$cleanedRoot}\nendobj\n";
        $appendedObjsStr .= $rootObjStr;
        $updatedObjects[$rootObjNum] = ['offset' => $rootOffset, 'gen' => $rootGen];
    }

    $trailerExtras = ($encClause !== '' ? (' ' . $encClause) : '')
                   . ($idClause !== '' ? (' ' . $idClause) : '');

    if ($topSec['type'] === 'classic') {
        $newSize    = $nextNewId;
        $xrefOffset = $infoOffset + strlen($appendedObjsStr);
        ksort($updatedObjects);

        $xrefSubsections = '';
        $ids = array_keys($updatedObjects);
        $i = 0;
        $totalIds = count($ids);
        while ($i < $totalIds) {
            $startId = $ids[$i];
            $run = [];
            while ($i < $totalIds && $ids[$i] === $startId + count($run)) {
                $run[] = $updatedObjects[$ids[$i]];
                $i++;
            }
            $xrefSubsections .= "{$startId} " . count($run) . "\n";
            foreach ($run as $entry) {
                $xrefSubsections .= sprintf("%010d %05d n \r\n", $entry['offset'], $entry['gen']);
            }
        }

        $trailerStr = "trailer\n<< /Size {$newSize} /Prev {$oldStartXref} /Root {$rootRef} /Info {$newInfoId} 0 R"
                    . $trailerExtras
                    . " >>\nstartxref\n{$xrefOffset}\n%%EOF\n";
        $appendData = $prefixNl . $appendedObjsStr . "xref\n" . $xrefSubsections . $trailerStr;
    } else {
        // PDF 1.5+ /Type /XRef incremental stream (/W [1 5 2] -> 8 bytes per entry; xref streams remain unencrypted per spec)
        $xrefObjId  = $nextNewId;
        $newSize    = $xrefObjId + 1;
        $xrefOffset = $infoOffset + strlen($appendedObjsStr);
        $updatedObjects[$xrefObjId] = ['offset' => $xrefOffset, 'gen' => 0];
        ksort($updatedObjects);

        $packEntry = static function (int $type, int $val, int $gen): string {
            $hi = ($val >> 32) & 0xFF;
            $lo = $val & 0xFFFFFFFF;
            return chr($type) . chr($hi) . pack('N', $lo) . pack('n', $gen);
        };

        $indexPairs = [];
        $binStream  = '';
        $ids        = array_keys($updatedObjects);
        $i          = 0;
        $totalIds   = count($ids);
        while ($i < $totalIds) {
            $startId = $ids[$i];
            $count   = 0;
            while ($i < $totalIds && $ids[$i] === $startId + $count) {
                $entry = $updatedObjects[$ids[$i]];
                $binStream .= $packEntry(1, $entry['offset'], $entry['gen']);
                $count++;
                $i++;
            }
            $indexPairs[] = "{$startId} {$count}";
        }
        $binLen   = strlen($binStream);
        $indexStr = implode(' ', $indexPairs);

        $xrefStreamObj = "{$xrefObjId} 0 obj\n"
            . "<< /Type /XRef /Size {$newSize} /W [1 5 2] /Index [{$indexStr}] "
            . "/Prev {$oldStartXref} /Root {$rootRef} /Info {$newInfoId} 0 R"
            . $trailerExtras
            . " /Length {$binLen} >>\nstream\n{$binStream}\nendstream\nendobj\n"
            . "startxref\n{$xrefOffset}\n%%EOF\n";

        $appendData = $prefixNl . $appendedObjsStr . $xrefStreamObj;
    }

    fseek($fh, $fileSize);
    $written = fwrite($fh, $appendData);
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);

    if ($written === false || $written !== strlen($appendData)) {
        return ['ok' => false, 'locked' => false, 'message' => 'Failed writing metadata bytes to PDF on NAS.'];
    }

    return ['ok' => true, 'locked' => false, 'message' => 'PDF metadata updated on NAS.'];
}

/**
 * Update metadata (and optional cover asset) inside an unlocked .epub file.
 */
function writeEpubMetadata(string $filePath, array $meta, ?string $newCoverAbsPath = null): array {
    if (!class_exists('ZipArchive') || !is_file($filePath)) {
        return ['ok' => false, 'locked' => false, 'message' => 'EPUB file not found on NAS storage.'];
    }
    if (isEpubLocked($filePath)) {
        return ['ok' => false, 'locked' => true, 'message' => 'This EPUB requires a password and is not accepted right now.'];
    }
    if (!isNasFileWritable($filePath)) {
        return ['ok' => false, 'locked' => false, 'message' => 'EPUB file on NAS is read-only and cannot be modified.'];
    }

    $zip = new ZipArchive();
    if ($zip->open($filePath) !== true) {
        return ['ok' => false, 'locked' => true, 'message' => 'Unable to open EPUB archive; it may be corrupted or locked.'];
    }

    $opfPath = findEpubOpfPath($zip);
    if ($opfPath === null) {
        $zip->close();
        return ['ok' => false, 'locked' => false, 'message' => 'EPUB package (.opf) file could not be located inside archive.'];
    }

    $opfXml = $zip->getFromName($opfPath);
    if ($opfXml === false) {
        $zip->close();
        return ['ok' => false, 'locked' => false, 'message' => 'Could not read EPUB package metadata XML.'];
    }

    $dom = new DOMDocument();
    $dom->preserveWhiteSpace = true;
    $dom->formatOutput = false;
    $prevUseErrors = libxml_use_internal_errors(true);
    $loaded = $dom->loadXML($opfXml);
    libxml_clear_errors();
    libxml_use_internal_errors($prevUseErrors);

    if (!$loaded) {
        $zip->close();
        return ['ok' => false, 'locked' => false, 'message' => 'EPUB package XML is malformed and cannot be safely edited.'];
    }

    $package = $dom->documentElement;
    if ($package && !$package->hasAttribute('xmlns:dc')) {
        $package->setAttribute('xmlns:dc', EPUB_DC_NS);
    }
    if ($package && !$package->hasAttribute('xmlns:opf')) {
        $package->setAttribute('xmlns:opf', EPUB_OPF_NS);
    }

    $metadataNode = null;
    foreach ($dom->getElementsByTagName('*') as $el) {
        if ($el->localName === 'metadata') {
            $metadataNode = $el;
            break;
        }
    }
    if (!$metadataNode) {
        $zip->close();
        return ['ok' => false, 'locked' => false, 'message' => 'EPUB <metadata> section not found.'];
    }

    if (!$metadataNode->hasAttribute('xmlns:dc') && (!$package || !$package->hasAttribute('xmlns:dc'))) {
        $metadataNode->setAttribute('xmlns:dc', EPUB_DC_NS);
    }
    if (!$metadataNode->hasAttribute('xmlns:opf') && (!$package || !$package->hasAttribute('xmlns:opf'))) {
        $metadataNode->setAttribute('xmlns:opf', EPUB_OPF_NS);
    }

    $removeLocalElements = static function (DOMElement $parent, string $localName, ?callable $filter = null): void {
        $toRemove = [];
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === $localName) {
                if ($filter === null || $filter($child)) {
                    $toRemove[] = $child;
                }
            }
        }
        foreach ($toRemove as $n) {
            $parent->removeChild($n);
        }
    };

    $upsertDcElement = static function (DOMDocument $dom, DOMElement $parent, string $localName, string $value) use ($removeLocalElements): void {
        $existing = [];
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === $localName) {
                $existing[] = $child;
            }
        }
        $valTrim = trim($value);
        if ($valTrim === '') {
            foreach ($existing as $node) {
                $parent->removeChild($node);
            }
            return;
        }
        if (!empty($existing)) {
            $first = array_shift($existing);
            while ($first->firstChild) {
                $first->removeChild($first->firstChild);
            }
            $first->appendChild($dom->createTextNode($valTrim));
            foreach ($existing as $extra) {
                $parent->removeChild($extra);
            }
            return;
        }
        $el = $dom->createElementNS(EPUB_DC_NS, 'dc:' . $localName);
        $el->appendChild($dom->createTextNode($valTrim));
        $parent->appendChild($el);
    };

    // 1. Title
    $upsertDcElement($dom, $metadataNode, 'title', (string) ($meta['title'] ?? ''));

    // 2. Course Subject (<meta name="jhcsc:subject">) & Topic Tags (<dc:subject> + <meta name="jhcsc:tags">)
    $subjectVal = trim((string) ($meta['subject'] ?? ''));
    $removeLocalElements($metadataNode, 'meta', static function (DOMElement $el): bool {
        return $el->getAttribute('name') === 'jhcsc:subject';
    });
    if ($subjectVal !== '') {
        $opfNsUri = $metadataNode->namespaceURI ?: EPUB_OPF_NS;
        $subjMeta = ($opfNsUri === EPUB_OPF_NS)
            ? $dom->createElementNS(EPUB_OPF_NS, 'meta')
            : $dom->createElement('meta');
        $subjMeta->setAttribute('name', 'jhcsc:subject');
        $subjMeta->setAttribute('content', $subjectVal);
        $metadataNode->appendChild($subjMeta);
    }

    $tagsVal = normalizeBookTagsString((string) ($meta['tags'] ?? ''));
    $removeLocalElements($metadataNode, 'subject');
    $removeLocalElements($metadataNode, 'meta', static function (DOMElement $el): bool {
        return $el->getAttribute('name') === 'jhcsc:tags';
    });
    if ($tagsVal !== '') {
        foreach (explode(',', $tagsVal) as $tItem) {
            $tClean = trim($tItem);
            if ($tClean !== '') {
                $tEl = $dom->createElementNS(EPUB_DC_NS, 'dc:subject');
                $tEl->appendChild($dom->createTextNode($tClean));
                $metadataNode->appendChild($tEl);
            }
        }
        $opfNsUri = $metadataNode->namespaceURI ?: EPUB_OPF_NS;
        $tagsMeta = ($opfNsUri === EPUB_OPF_NS)
            ? $dom->createElementNS(EPUB_OPF_NS, 'meta')
            : $dom->createElement('meta');
        $tagsMeta->setAttribute('name', 'jhcsc:tags');
        $tagsMeta->setAttribute('content', $tagsVal);
        $metadataNode->appendChild($tagsMeta);
    }

    // 2b. Campus (JHCSC round-trip meta)
    $campusVal = trim((string) ($meta['campus'] ?? ''));
    $removeLocalElements($metadataNode, 'meta', static function (DOMElement $el): bool {
        return $el->getAttribute('name') === 'jhcsc:campus';
    });
    if ($campusVal !== '') {
        $opfNsUri = $metadataNode->namespaceURI ?: EPUB_OPF_NS;
        $cmpMeta  = ($opfNsUri === EPUB_OPF_NS)
            ? $dom->createElementNS(EPUB_OPF_NS, 'meta')
            : $dom->createElement('meta');
        $cmpMeta->setAttribute('name', 'jhcsc:campus');
        $cmpMeta->setAttribute('content', $campusVal);
        $metadataNode->appendChild($cmpMeta);
    }

    // 3. Author (preserve any non-author contributors; replace primary author entries)
    $removeLocalElements($metadataNode, 'creator', static function (DOMElement $el): bool {
        $role = strtolower(trim($el->getAttributeNS(EPUB_OPF_NS, 'role') ?: $el->getAttribute('opf:role')));
        return ($role === '' || $role === 'aut');
    });
    $authorVal = trim((string) ($meta['author'] ?? ''));
    if ($authorVal !== '') {
        $cEl = $dom->createElementNS(EPUB_DC_NS, 'dc:creator');
        $cEl->setAttributeNS(EPUB_OPF_NS, 'opf:role', 'aut');
        $cEl->appendChild($dom->createTextNode($authorVal));
        $metadataNode->appendChild($cEl);
    }

    // 3. Publisher
    $upsertDcElement($dom, $metadataNode, 'publisher', (string) ($meta['publisher'] ?? ''));

    // 4. Year Published / Edition
    $yearEd = trim((string) ($meta['year_published_edition'] ?? ''));
    $removeLocalElements($metadataNode, 'meta', static function (DOMElement $el): bool {
        return $el->getAttribute('name') === 'jhcsc:year_published_edition';
    });
    if ($yearEd !== '') {
        $opfNsUri = $metadataNode->namespaceURI ?: EPUB_OPF_NS;
        $metaEl = ($opfNsUri === EPUB_OPF_NS)
            ? $dom->createElementNS(EPUB_OPF_NS, 'meta')
            : $dom->createElement('meta');
        $metaEl->setAttribute('name', 'jhcsc:year_published_edition');
        $metaEl->setAttribute('content', $yearEd);
        $metadataNode->appendChild($metaEl);

        if (preg_match('/\b(1[89]\d{2}|20\d{2})\b/', $yearEd, $ym)) {
            $upsertDcElement($dom, $metadataNode, 'date', $ym[1]);
        }
    } else {
        $removeLocalElements($metadataNode, 'date', static function (DOMElement $el): bool {
            $ev = strtolower(trim($el->getAttributeNS(EPUB_OPF_NS, 'event') ?: $el->getAttribute('opf:event')));
            return $ev === '' || $ev === 'publication';
        });
    }

    // 5. Language
    $upsertDcElement($dom, $metadataNode, 'language', (string) ($meta['language'] ?? ''));

    // 6. ISBN (<dc:identifier opf:scheme="ISBN"> preserving any package unique-identifier attribute)
    $isbnVal = trim((string) ($meta['isbn'] ?? ''));
    $removeLocalElements($metadataNode, 'meta', static function (DOMElement $el): bool {
        return $el->getAttribute('name') === 'jhcsc:isbn';
    });
    $uniqueIdAttr   = $package ? trim($package->getAttribute('unique-identifier')) : '';
    $uniqueIsbnNode = null;
    $otherIsbnNodes = [];
    foreach ($metadataNode->childNodes as $child) {
        if (!($child instanceof DOMElement) || $child->localName !== 'identifier') {
            continue;
        }
        $scheme = strtolower(trim(
            $child->getAttributeNS(EPUB_OPF_NS, 'scheme')
            ?: ($child->getAttribute('opf:scheme') ?: $child->getAttribute('scheme'))
        ));
        $txt      = trim($child->textContent);
        $stripped = normalizeIsbnString($txt);
        $isIsbn   = (
            $scheme === 'isbn' ||
            stripos($txt, 'urn:isbn:') === 0 ||
            ($stripped !== '' && isIsbnFormatMatch($stripped))
        );
        if ($isIsbn) {
            $cid = trim($child->getAttribute('id'));
            if ($uniqueIdAttr !== '' && $cid === $uniqueIdAttr && $uniqueIsbnNode === null) {
                $uniqueIsbnNode = $child;
            } else {
                $otherIsbnNodes[] = $child;
            }
        }
    }
    foreach ($otherIsbnNodes as $remNode) {
        $metadataNode->removeChild($remNode);
    }
    if ($uniqueIsbnNode !== null) {
        while ($uniqueIsbnNode->firstChild) {
            $uniqueIsbnNode->removeChild($uniqueIsbnNode->firstChild);
        }
        if ($isbnVal !== '') {
            $uniqueIsbnNode->appendChild($dom->createTextNode($isbnVal));
            $uniqueIsbnNode->setAttributeNS(EPUB_OPF_NS, 'opf:scheme', 'ISBN');
        } else {
            $fallbackUuid = sprintf(
                '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
                random_int(0, 0xffff),
                random_int(0, 0xffff),
                random_int(0, 0xffff),
                random_int(0, 0x0fff) | 0x4000,
                random_int(0, 0x3fff) | 0x8000,
                random_int(0, 0xffff),
                random_int(0, 0xffff),
                random_int(0, 0xffff)
            );
            $uniqueIsbnNode->appendChild($dom->createTextNode($fallbackUuid));
            $uniqueIsbnNode->removeAttribute('scheme');
            $uniqueIsbnNode->removeAttributeNS(EPUB_OPF_NS, 'scheme');
            $uniqueIsbnNode->setAttributeNS(EPUB_OPF_NS, 'opf:scheme', 'uuid');
        }
    } elseif ($isbnVal !== '') {
        $idEl = $dom->createElementNS(EPUB_DC_NS, 'dc:identifier');
        $idEl->setAttributeNS(EPUB_OPF_NS, 'opf:scheme', 'ISBN');
        $idEl->appendChild($dom->createTextNode($isbnVal));
        $metadataNode->appendChild($idEl);
    }

    // 7. Description
    $upsertDcElement($dom, $metadataNode, 'description', (string) ($meta['description'] ?? ''));

    // Optional: update existing cover asset OR embed a new cover asset into OPF manifest & ZIP
    if ($newCoverAbsPath !== null && is_file($newCoverAbsPath)) {
        $xp = new DOMXPath($dom);
        $xp->registerNamespace('opf', EPUB_OPF_NS);
        $coverZipPath = findEpubCoverZipPath($zip, $xp, $opfPath);
        $rawCoverBytes = @file_get_contents($newCoverAbsPath);

        if ($rawCoverBytes !== false) {
            $targetExt   = $coverZipPath !== null ? strtolower(pathinfo($coverZipPath, PATHINFO_EXTENSION)) : 'jpg';
            $coverBytes  = $rawCoverBytes;
            if (function_exists('imagecreatefromstring') && ($im = @imagecreatefromstring($rawCoverBytes)) !== false) {
                ob_start();
                if ($targetExt === 'png') {
                    imagepng($im);
                } else {
                    imagejpeg($im, null, 88);
                    $targetExt = 'jpg';
                }
                $converted = ob_get_clean();
                imagedestroy($im);
                if ($converted !== false && $converted !== '') {
                    $coverBytes = $converted;
                }
            }

            if ($coverZipPath !== null) {
                $zip->addFromString($coverZipPath, $coverBytes);
            } else {
                $manifestNode = null;
                foreach ($dom->getElementsByTagName('*') as $el) {
                    if ($el->localName === 'manifest') {
                        $manifestNode = $el;
                        break;
                    }
                }
                if ($manifestNode) {
                    $opfDir = dirname($opfPath);
                    $coverHref = 'jhcsc_cover_' . time() . '.' . ($targetExt === 'png' ? 'png' : 'jpg');
                    $newZipPath = ($opfDir !== '.' && $opfDir !== '') ? ($opfDir . '/' . $coverHref) : $coverHref;
                    if ($zip->addFromString($newZipPath, $coverBytes)) {
                        $itemId = 'jhcsc-cover-image';
                        $opfNsUri = $manifestNode->namespaceURI ?: EPUB_OPF_NS;
                        $itemEl = ($opfNsUri === EPUB_OPF_NS)
                            ? $dom->createElementNS(EPUB_OPF_NS, 'item')
                            : $dom->createElement('item');
                        $itemEl->setAttribute('id', $itemId);
                        $itemEl->setAttribute('href', $coverHref);
                        $itemEl->setAttribute('media-type', $targetExt === 'png' ? 'image/png' : 'image/jpeg');
                        $itemEl->setAttribute('properties', 'cover-image');
                        $manifestNode->appendChild($itemEl);

                        $removeLocalElements($metadataNode, 'meta', static function (DOMElement $el): bool {
                            return strtolower(trim($el->getAttribute('name'))) === 'cover';
                        });
                        $metaNsUri = $metadataNode->namespaceURI ?: EPUB_OPF_NS;
                        $coverMeta = ($metaNsUri === EPUB_OPF_NS)
                            ? $dom->createElementNS(EPUB_OPF_NS, 'meta')
                            : $dom->createElement('meta');
                        $coverMeta->setAttribute('name', 'cover');
                        $coverMeta->setAttribute('content', $itemId);
                        $metadataNode->appendChild($coverMeta);
                    }
                }
            }
        }
    }

    $updatedXml = $dom->saveXML();
    if ($updatedXml === false || !$zip->addFromString($opfPath, $updatedXml)) {
        $zip->close();
        return ['ok' => false, 'locked' => false, 'message' => 'Failed writing updated OPF metadata into EPUB archive.'];
    }

    if (!$zip->close()) {
        return ['ok' => false, 'locked' => false, 'message' => 'Failed saving updated EPUB archive on NAS.'];
    }

    return ['ok' => true, 'locked' => false, 'message' => 'EPUB metadata updated on NAS.'];
}

/**
 * Unified metadata writer for both unlocked .epub and .pdf files.
 */
function writeEbookMetadata(string $filePath, array $meta, ?string $newCoverAbsPath = null): array {
    $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
    if ($ext === 'epub') {
        return writeEpubMetadata($filePath, $meta, $newCoverAbsPath);
    }
    if ($ext === 'pdf') {
        return writePdfMetadata($filePath, $meta);
    }
    return ['ok' => false, 'locked' => false, 'message' => 'Unsupported file format for embedded metadata update.'];
}
