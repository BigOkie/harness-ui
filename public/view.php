<?php
declare(strict_types=1);

$config = require '/srv/harness-ui/bootstrap.php';
$runsDir = $config['runs_dir'];

$id = (string)($_GET['id'] ?? '');
$id = basename($id);

if (!preg_match('/^[0-9]{8}_[0-9]{6}_[a-fA-F0-9]{6,32}$/', $id)) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Invalid id\n";
    exit;
}

$runPath = $runsDir . '/' . $id;

$metaFile = $runPath . '/meta.json';
$outFile  = $runPath . '/stdout.log';
$errFile  = $runPath . '/stderr.log';

if (!is_dir($runPath)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Run not found: {$id}\n";
    exit;
}

$meta = is_file($metaFile)
    ? json_decode((string)file_get_contents($metaFile), true)
    : [];

$out = is_file($outFile)
    ? (string)file_get_contents($outFile)
    : '';

$err = is_file($errFile)
    ? (string)file_get_contents($errFile)
    : '';

function h(string $value): string
{
    return htmlspecialchars(
        $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

// Discover available artifacts.
$artifactsDir = $runPath . '/artifacts';
$files = [];

if (is_dir($artifactsDir)) {
    foreach (scandir($artifactsDir) ?: [] as $f) {
        if ($f === '.' || $f === '..') {
            continue;
        }

        if (is_file($artifactsDir . '/' . $f)) {
            $files[] = $f;
        }
    }
}

sort($files);

// CSV preview configuration.
$csvFile = $_GET['csv'] ?? '';
$csvHeaders = [];
$csvRows = [];
$csvError = '';
$csvTruncated = false;

$csvRowLimit = 100;
$csvSizeLimit = 5 * 1024 * 1024;

if (!is_string($csvFile)) {
    $csvFile = '';
    $csvError = 'Invalid CSV selection.';
}

if ($csvFile !== '') {
    if (
        !preg_match('/^[a-zA-Z0-9._-]{1,200}$/', $csvFile) ||
        strtolower(pathinfo($csvFile, PATHINFO_EXTENSION)) !== 'csv' ||
        !in_array($csvFile, $files, true)
    ) {
        $csvError = 'Invalid CSV artifact.';
    } else {
        $artifactRoot = realpath($artifactsDir);
        $csvPath = realpath($artifactsDir . '/' . $csvFile);

        if (
            $artifactRoot === false ||
            $csvPath === false ||
            dirname($csvPath) !== $artifactRoot ||
            !is_file($csvPath) ||
            !is_readable($csvPath)
        ) {
            $csvError = 'CSV artifact is not accessible.';
        } else {
            $csvSize = filesize($csvPath);

            if ($csvSize === false || $csvSize > $csvSizeLimit) {
                $csvError = 'CSV exceeds the 5 MiB preview limit. '
                    . 'Please download the complete report.';
            } else {
                $handle = fopen($csvPath, 'r');

                if ($handle === false) {
                    $csvError = 'Unable to open CSV artifact.';
                } else {
                    try {
                        $headers = fgetcsv(
                            $handle, 0, ',', '"', ''
                        );

                        if ($headers === false || $headers === [null]) {
                            $csvError = 'CSV report is empty.';
                        } else {
                            $csvHeaders = $headers;

                            // Remove an optional UTF-8 BOM.
                            $csvHeaders[0] = preg_replace(
                                '/^\xEF\xBB\xBF/',
                                '',
                                (string)$csvHeaders[0]
                            );

                            while (
                                ($row = fgetcsv(
                                    $handle, 0, ',', '"', ''
                                )) !== false
                            ) {
                                if ($row === [null]) {
                                    continue;
                                }

                                if (count($csvRows) >= $csvRowLimit) {
                                    $csvTruncated = true;
                                    break;
                                }

                                // Preserve unexpected additional columns.
                                while (count($csvHeaders) < count($row)) {
                                    $csvHeaders[] = 'Column '
                                        . (count($csvHeaders) + 1);
                                }

                                $csvRows[] = $row;
                            }
                        }
                    } finally {
                        fclose($handle);
                    }
                }
            }
        }
    }
}

function prettyJson(string $value): string
{
    $decoded = json_decode($value);

    if (json_last_error() !== JSON_ERROR_NONE) {
        return $value;
    }

    $formatted = json_encode(
        $decoded,
        JSON_PRETTY_PRINT |
        JSON_UNESCAPED_SLASHES |
        JSON_UNESCAPED_UNICODE
    );

    return $formatted !== false ? $formatted : $value;
}
?>
<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <title>Run <?= h($id) ?></title>

  <style>
    body {
        font-family: sans-serif;
        margin: 24px;
    }

    pre {
        background: #111;
        color: #eee;
        padding: 12px;
        white-space: pre-wrap;
        overflow-wrap: anywhere;
    }

    .box {
        margin-top: 14px;
    }

    .artifact-list li {
        margin-bottom: 8px;
    }

    .csv-link {
        margin-left: 10px;
    }

    .csv-preview {
        margin-top: 20px;
    }

    .csv-toolbar {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 16px;
        margin-bottom: 12px;
    }

    .csv-toolbar h3 {
        margin: 0;
    }

    .csv-info {
        color: #666;
        font-size: 0.9em;
        margin-bottom: 12px;
    }

    .csv-error {
        color: #a61b1b;
        background: #fff0f0;
        border: 1px solid #e0aaaa;
        padding: 12px;
        border-radius: 4px;
    }

    .csv-scroll {
        overflow: auto;
        max-height: 65vh;
        border: 1px solid #ccc;
        border-radius: 4px;
    }

    .csv-table {
        border-collapse: separate;
        border-spacing: 0;
        width: 100%;
        font-size: 13px;
    }

    .csv-table th,
    .csv-table td {
        padding: 8px 10px;
        text-align: left;
        vertical-align: top;
        border-bottom: 1px solid #ddd;
        border-right: 1px solid #ddd;
        white-space: nowrap;
    }

    .csv-table th {
        position: sticky;
        top: 0;
        z-index: 1;
        background: #e8edf2;
        color: #222;
    }

    .csv-table tbody tr:nth-child(even) {
        background: #f5f7fa;
    }

    .csv-table tbody tr:hover {
        background: #eaf2ff;
    }

    .csv-table .wrap-cell {
        white-space: normal;
        min-width: 160px;
        max-width: 350px;
        overflow-wrap: anywhere;
    }

    .csv-table .numeric-cell {
        text-align: right;
        font-variant-numeric: tabular-nums;
    }

    .result-pass,
    .result-fail {
        display: inline-block;
        padding: 3px 8px;
        border-radius: 4px;
        font-weight: bold;
        font-size: 12px;
    }

    .result-pass {
        background: #d9f2df;
        color: #176b2c;
    }

    .result-fail {
        background: #fce0e0;
        color: #a61b1b;
    }

    .json-cell summary {
        cursor: pointer;
        color: #1756a9;
    }

    .json-cell pre {
        margin: 8px 0 0;
        min-width: 320px;
        max-width: 600px;
        max-height: 400px;
        overflow: auto;
        font-size: 12px;
        white-space: pre-wrap;
        overflow-wrap: anywhere;
    }
  </style>
</head>

<body>
  <h2>Run <?= h($id) ?></h2>

  <div>
    <a href="/runs.php">Back to runs</a>
  </div>

  <div class="box">
    <h3>Metadata</h3>
    <pre><?= h(json_encode(
        $meta,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
    ) ?: '{}') ?></pre>
  </div>

  <div class="box">
    <h3>stdout</h3>
    <pre><?= h($out) ?></pre>
  </div>

  <div class="box">
    <h3>stderr</h3>
    <pre><?= h($err) ?></pre>
  </div>

  <div class="box">
    <h3>Artifacts</h3>

    <?php if (empty($files)): ?>
      <div>(none)</div>
    <?php else: ?>
      <ul class="artifact-list">
        <?php foreach ($files as $f): ?>
          <li>
            <a href="/download.php?run=<?= urlencode($id) ?>&amp;file=<?= urlencode($f) ?>">
              <?= h($f) ?>
            </a>

            (<?= (int)filesize($artifactsDir . '/' . $f) ?> bytes)

            <?php if (
                strtolower(pathinfo($f, PATHINFO_EXTENSION)) === 'csv'
            ): ?>
              <a class="csv-link"
                 href="/view.php?id=<?= urlencode($id) ?>&amp;csv=<?= urlencode($f) ?>#csv-preview">
                View CSV
              </a>
            <?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </div>

  <?php if ($csvFile !== '' || $csvError !== ''): ?>
    <div class="csv-preview" id="csv-preview">

      <div class="csv-toolbar">
        <h3>CSV Preview: <?= h($csvFile) ?></h3>

        <?php if ($csvError === ''): ?>
          <a href="/download.php?run=<?= urlencode($id) ?>&amp;file=<?= urlencode($csvFile) ?>">
            Download CSV
          </a>
        <?php endif; ?>

        <a href="/view.php?id=<?= urlencode($id) ?>">
          Close preview
        </a>
      </div>

      <?php if ($csvError !== ''): ?>

        <div class="csv-error">
          <?= h($csvError) ?>
        </div>

      <?php else: ?>

        <div class="csv-info">
          Showing <?= count($csvRows) ?> data rows.

          <?php if ($csvTruncated): ?>
            Preview limited to <?= $csvRowLimit ?> rows.
            Download the CSV for the complete report.
          <?php endif; ?>
        </div>

        <div class="csv-scroll">
          <table class="csv-table">
            <thead>
              <tr>
                <th scope="col">#</th>

                <?php foreach ($csvHeaders as $header): ?>
                  <th scope="col"><?= h((string)$header) ?></th>
                <?php endforeach; ?>
              </tr>
            </thead>

            <tbody>
              <?php foreach ($csvRows as $index => $row): ?>
                <tr>
                  <td class="numeric-cell">
                    <?= $index + 1 ?>
                  </td>

                  <?php foreach ($csvHeaders as $column => $header): ?>
                    <?php
                      $value = (string)($row[$column] ?? '');
                      $columnName = strtolower(trim((string)$header));
                    ?>

                    <?php if ($columnName === 'success'): ?>

                      <td>
                        <?php
                          $result = strtolower(trim($value));
                        ?>

                        <?php if (
                            in_array(
                                $result,
                                ['1', 'true', 'yes', 'pass', 'passed'],
                                true
                            )
                        ): ?>
                          <span class="result-pass">PASS</span>

                        <?php elseif (
                            in_array(
                                $result,
                                ['0', 'false', 'no', 'fail', 'failed'],
                                true
                            )
                        ): ?>
                          <span class="result-fail">FAIL</span>

                        <?php else: ?>
                          <?= h($value) ?>
                        <?php endif; ?>
                      </td>

                    <?php elseif (
                        in_array(
                            $columnName,
                            ['request_json', 'response_json', 'raw_request', 'raw_response'],
                            true
                        )
                    ): ?>

                      <td class="json-cell">
                        <?php if ($value !== ''): ?>
                          <details>
                            <summary>
                              View JSON
                              (<?= number_format(strlen($value)) ?> bytes)
                            </summary>
                            <pre><?= h(prettyJson($value)) ?></pre>
                          </details>
                        <?php else: ?>
                          &mdash;
                        <?php endif; ?>
                      </td>

                    <?php elseif (
                        in_array(
                            $columnName,
                            ['description', 'error', 'path'],
                            true
                        )
                    ): ?>

                      <td class="wrap-cell">
                        <?= h($value) ?>
                      </td>

                    <?php elseif (
                        in_array(
                            $columnName,
                            ['status', 'latency_ms'],
                            true
                        )
                    ): ?>

                      <td class="numeric-cell">
                        <?= h($value) ?>
                      </td>

                    <?php else: ?>

                      <td><?= h($value) ?></td>

                    <?php endif; ?>
                  <?php endforeach; ?>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>

      <?php endif; ?>
    </div>
  <?php endif; ?>

</body>
</html>
