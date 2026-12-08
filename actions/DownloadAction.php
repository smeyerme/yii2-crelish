<?php

namespace giantbits\crelish\actions;

use app\workspace\models\Asset;
use Yii;
use yii\base\Action;
use yii\web\Response;
use yii\web\NotFoundHttpException;

/**
 * Action for handling file downloads with tracking
 */
class DownloadAction extends Action
{
    /**
     * Handles file download requests with asset tracking
     * 
     * @return Response
     * @throws NotFoundHttpException When asset UUID is missing, asset not found, or file not found
     */
    public function run(): Response
    {
    // Get the asset UUID
    /** @var string|null $uuid */
    $uuid = Yii::$app->request->get('uuid');
    if (empty($uuid)) {
      throw new NotFoundHttpException('No asset specified.');
    }

    // Get the asset
    /** @var Asset|null $asset */
    $asset = Asset::findOne($uuid);
    if (!$asset) {
      throw new NotFoundHttpException('Asset not found.');
    }

    // Build the file path
    /** @phpstan-ignore-next-line */
    $pathName = $asset->pathName;
    /** @phpstan-ignore-next-line */
    $fileName = $asset->fileName;
    $filePath = Yii::getAlias('@app/web') . (str_starts_with($pathName, '/') ? $pathName : '/' . $pathName);
    $filePath .= (str_ends_with($filePath, '/') ? '' : '/') . $fileName;

    // Check if file exists
    if (!file_exists($filePath)) {
      throw new NotFoundHttpException('File not found.');
    }

    $size = (int) filesize($filePath);
    $range = self::byteRange(Yii::$app->request->headers->get('Range'), $size);

    // A video player asks for many ranges while it plays and seeks; the download
    // is counted once, for the request that starts at the beginning.
    if (self::countsAsDownload($range)) {
      $this->trackDownload($asset);
    }

    // Sending the file takes as long as the visitor's connection does. Holding the
    // PHP session lock that long would make their next page wait for the download
    // to finish, so the session is written and released before the first byte.
    if (Yii::$app->has('session', true) && Yii::$app->session->getIsActive()) {
      Yii::$app->session->close();
    }

    // Clear any output buffers
    while (ob_get_level()) {
      ob_end_clean();
    }

    // LiteSpeed specific
    header('X-LiteSpeed-Cache-Control: no-cache');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Accept-Ranges: bytes');

    if ($range === false) {
      http_response_code(416);
      header('Content-Range: bytes */' . $size);
      exit;
    }

    // Basic headers
    /** @phpstan-ignore-next-line */
    header('Content-Type: ' . ($asset->mimeType ?? mime_content_type($filePath)));
    $inline = (bool) Yii::$app->request->get('inline', false);
    $disposition = $inline ? 'inline' : 'attachment';
    $quoted = '"' . str_replace('"', '\\"', $fileName) . '"';
    header('Content-Disposition: ' . $disposition . '; filename=' . $quoted);

    [$start, $end] = $range ?? [0, $size - 1];
    if ($range !== null) {
      http_response_code(206);
      header("Content-Range: bytes $start-$end/$size");
    }
    header('Content-Length: ' . ($size === 0 ? 0 : $end - $start + 1));

    // Send file in chunks
    /** @var resource|false $handle */
    $handle = fopen($filePath, 'rb');
    if ($handle === false) {
        throw new NotFoundHttpException('Unable to open file.');
    }
    $chunkSize = 8192; // Smaller chunks sometimes work better with LiteSpeed
    fseek($handle, $start);
    $left = $size === 0 ? 0 : $end - $start + 1;

    while ($left > 0 && !feof($handle) && !connection_aborted()) {
      $chunk = fread($handle, min($chunkSize, $left));
      if ($chunk === false || $chunk === '') {
        break;
      }
      echo $chunk;
      $left -= strlen($chunk);
      flush();
    }

    fclose($handle);
    exit; // Direct exit instead of Yii::$app->end()
    }

    /**
     * The byte range a Range header asks for (RFC 9110): [first, last] within the
     * file, null for the whole file (no header, another unit, several ranges or an
     * invalid one: a server may ignore those), false when it cannot be satisfied (416).
     *
     * @return array{0: int, 1: int}|false|null
     */
    public static function byteRange(?string $header, int $size): array|false|null
    {
      if ($header === null || $size <= 0
        || !preg_match('/^\s*bytes\s*=\s*(\d*)\s*-\s*(\d*)\s*$/i', $header, $m)
        || ($m[1] === '' && $m[2] === '')) {
        return null;
      }
      if ($m[1] === '') {
        $suffix = (int) $m[2];
        return $suffix === 0 ? false : [max(0, $size - $suffix), $size - 1];
      }
      $first = (int) $m[1];
      if ($m[2] !== '' && (int) $m[2] < $first) {
        return null;
      }
      return $first >= $size ? false : [$first, $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1)];
    }

    /** @param array{0: int, 1: int}|false|null $range */
    public static function countsAsDownload(array|false|null $range): bool
    {
      return $range === null || (is_array($range) && $range[0] === 0);
    }

    /**
     * Track the download in analytics_element_views with type="download"
     * 
     * @param Asset $asset
     * @return bool
     */
    private function trackDownload(Asset $asset): bool
    {
        // Skip if analytics component isn't available
        if (!isset(Yii::$app->crelishAnalytics) || !Yii::$app->crelishAnalytics->enabled) {
            return false;
        }
        
        // Get page UUID from referrer or fallback to entry point
        /** @var array{uuid?: string}|null $entryPoint */
        $entryPoint = Yii::$app->controller->entryPoint ?? null;
        /** @var string $pageUuid */
        $pageUuid = $entryPoint['uuid'] ?? 'direct';
            
        // Track using the existing trackElementView method with type="download"
        /** @phpstan-ignore-next-line */
        return Yii::$app->crelishAnalytics->trackElementView(
            /** @phpstan-ignore-next-line */
            $asset->uuid,
            'asset',
            $pageUuid,
            'download'
        );
    }
    
}