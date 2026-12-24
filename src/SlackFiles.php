<?php

namespace Ejonasson\SlackMock;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The files people have uploaded in a modal.
 *
 * @internal
 */
class SlackFiles
{
    private const string URL = 'https://files.slack.com/files-pri/'.Interaction::TEAM.'-';

    public function __construct(private readonly string $directory)
    {
    }

    /**
     * @return array<string, mixed> The file as Slack describes it to the app
     */
    public function add(string $path, string $user, ?string $name = null): array
    {
        if (! File::isFile($path)) {
            throw new InvalidArgumentException("There is no file at \"{$path}\".");
        }

        $name = basename($name ?? $path);
        $type = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $id = 'F'.Str::upper(Str::random(10));
        $url = self::URL."{$id}/".rawurlencode($name);
        $file = [
            'id' => $id,
            'created' => now()->getTimestamp(),
            'timestamp' => now()->getTimestamp(),
            'name' => $name,
            'title' => $name,
            'mimetype' => File::mimeType($path) ?: 'application/octet-stream',
            'filetype' => $type,
            'pretty_type' => Str::upper($type),
            'user' => SlackUser::id($user),
            'user_team' => Interaction::TEAM,
            'editable' => false,
            'size' => File::size($path),
            'mode' => 'hosted',
            'is_external' => false,
            'external_type' => '',
            'is_public' => false,
            'public_url_shared' => false,
            'url_private' => $url,
            'url_private_download' => $url,
            'permalink' => "https://mock.slack.com/files/{$id}",
        ];

        File::ensureDirectoryExists($this->directory);
        File::copy($path, "{$this->directory}/{$id}");
        File::put("{$this->directory}/{$id}.json", json_encode($file, JSON_THROW_ON_ERROR));

        return $file;
    }

    /**
     * @param  string  $reference  The file's ID, or a URL that holds it
     * @return array<string, mixed>|null
     */
    public function find(string $reference): ?array
    {
        $isFile = preg_match('~(?:^|[-/])(F[A-Z0-9]{10})(?:/|$)~', $reference, $match) === 1 && File::exists("{$this->directory}/{$match[1]}.json");

        return $isFile ? json_decode(File::get("{$this->directory}/{$match[1]}.json"), true, flags: JSON_THROW_ON_ERROR) : null;
    }

    public function contents(string $id): string
    {
        return File::get("{$this->directory}/{$id}");
    }

    /**
     * Where a page that loads nothing can find an image. Null when the mock does not have the file.
     *
     * @param  array<string, mixed>  $image  An image block or element
     */
    public function source(array $image): ?string
    {
        if (! isset($image['slack_file'])) {
            return $image['image_url'] ?? null;
        }

        $file = $this->find($image['slack_file']['id'] ?? $image['slack_file']['url'] ?? '');

        return $file === null ? null : "data:{$file['mimetype']};base64,".base64_encode($this->contents($file['id']));
    }
}
