<?php

declare(strict_types=1);

use App\Engine\Bootstrap\Bootstrap;
use App\Engine\Core\ExecutionContext;
use App\Engine\Http\Client\Client;
use App\Engine\Http\Request;
use App\Engine\Http\UploadedFile;
use App\Engine\Media\EditorImages;
use App\Engine\Media\MediaManager;
use App\Engine\Storage\S3\S3Disk;
use App\Engine\Storage\Storage;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__, 2) . '/vendor/autoload.php';

// The test runner creates the bucket and removes the entire temporary directory.
$base = $argv[1];
$disk = new S3Disk(new Client(), 'editor', 'us-east-1', 'S3RVER', 'S3RVER',
    'http://127.0.0.1:' . (int) $argv[2], true, '/cdn/images');
$storage = new Storage(['editor' => static fn() => $disk], 'editor');
$app = Bootstrap::create($base, ExecutionContext::cli(['laika']), [
    'app' => ['handle_errors' => false],
    'media' => ['editor_disk' => 'editor'],
]);
$app->container()->instance(Storage::class, $storage);
$library = new EditorImages($app, new MediaManager($storage, $app->config()));
$upload = static function (int $width, array $body = []) use ($base, $library): array {
    $file = $base . '/test-' . $width . '.png';
    imagepng(imagecreatetruecolor($width, 64), $file);
    $response = $library(Request::create('POST', '/images', [
        'body' => $body,
        'files' => ['image' => new UploadedFile($file, 'Sample.png', 'image/png', filesize($file))],
    ]));
    if ($response->status() !== ($body ? 200 : 201)) {
        throw new RuntimeException($response->body());
    }
    return $response->data();
};

$image = $upload(640);
$name = $image['name'];
$items = $library(Request::create('GET', '/images'))->data()['images'];
if (array_column($items, 'name') !== [$name] || $image['src'] !== '/cdn/images/' . $name
    || getimagesizefromstring($disk->get('thumbnails/' . $name))[0] !== 320) {
    throw new RuntimeException('Unexpected S3 library listing, URL or thumbnail.');
}
$replacement = $upload(480, ['action' => 'replace', 'name' => $name]);
if ($replacement['src'] !== $image['src'] || getimagesizefromstring($disk->get($name))[0] !== 480) {
    throw new RuntimeException('The replacement must preserve the URL and update the object.');
}
$deleted = $library(Request::create('POST', '/images', ['body' => ['action' => 'delete', 'name' => $name]]));
if ($deleted->status() !== 200 || $disk->files() !== []) {
    throw new RuntimeException('S3 deletion left objects in the bucket.');
}
echo "S3 image lifecycle passed.\n";
