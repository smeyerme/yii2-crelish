<?php

/**
 * DownloadAction: byte ranges (RFC 9110). Browsers ask for parts of a video to
 * seek, and Safari on iPhone/iPad plays a video only when the server answers
 * them with 206. A download counts once: the request that starts at byte 0.
 *
 * Run with:  php tests/DownloadRangeTest.php
 */

declare(strict_types=1);

require __DIR__ . '/shortlink/bootstrap.php';

use giantbits\crelish\actions\DownloadAction as D;

echo "\nNo usable Range header: the whole file\n";
check('no header', null, D::byteRange(null, 5000));
check('empty header', null, D::byteRange('', 5000));
check('another unit', null, D::byteRange('items=0-5', 5000));
check('several ranges are served whole', null, D::byteRange('bytes=0-1,5-6', 5000));
check('last before first is invalid, ignored', null, D::byteRange('bytes=10-5', 5000));
check('garbage', null, D::byteRange('bytes=abc', 5000));
check('empty file', null, D::byteRange('bytes=0-10', 0));

echo "\nSatisfiable ranges\n";
check('first kilobyte', [0, 1023], D::byteRange('bytes=0-1023', 5000));
check('open end', [1000, 4999], D::byteRange('bytes=1000-', 5000));
check('suffix', [4500, 4999], D::byteRange('bytes=-500', 5000));
check('suffix longer than the file', [0, 4999], D::byteRange('bytes=-9000', 5000));
check('end clamped to the file', [0, 4999], D::byteRange('bytes=0-99999', 5000));
check('spaces tolerated', [10, 20], D::byteRange('bytes = 10-20', 5000));
check('last byte', [4999, 4999], D::byteRange('bytes=4999-', 5000));

echo "\nUnsatisfiable: 416\n";
check('starts after the end', false, D::byteRange('bytes=5000-', 5000));
check('zero-length suffix', false, D::byteRange('bytes=-0', 5000));

echo "\nA download is counted once, not per seek\n";
check('whole file counts', true, D::countsAsDownload(null));
check('range from byte 0 counts', true, D::countsAsDownload([0, 1023]));
check('later range does not count', false, D::countsAsDownload([1000, 4999]));
check('unsatisfiable does not count', false, D::countsAsDownload(false));

shortLinkDone();
