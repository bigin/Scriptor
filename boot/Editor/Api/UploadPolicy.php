<?php

declare(strict_types=1);

namespace Scriptor\Boot\Editor\Api;

use Imanager\Domain\Field;
use Imanager\Enum\FieldType;
use Imanager\Files\UploadConstraints;

/**
 * Server-side upload policy for the editor upload endpoint.
 *
 * The policy is derived from the owning field (its type and its
 * `acceptedExtensions` / `maxSizeBytes` config), never from anything
 * the client sends. Every result carries an explicit extension and
 * MIME allow-list: a field that does not take uploads, or whose config
 * leaves no safe type, yields `null` and the upload is refused. There
 * is no permissive fallback.
 */
final class UploadPolicy
{
    /**
     * The only types the editor will ever store, with the MIME types
     * the content sniffer may report for them. A field's
     * `acceptedExtensions` config can narrow this set, never widen it.
     *
     * @var array<string, list<string>>
     */
    private const SAFE_TYPES = [
        'gif'  => ['image/gif'],
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
        'webp' => ['image/webp'],
        'pdf'  => ['application/pdf'],
        'zip'  => ['application/zip', 'application/x-zip-compressed'],
    ];

    private const IMAGE_EXTENSIONS = ['gif', 'jpg', 'jpeg', 'png', 'webp'];

    /** Size caps mirror the iManager field-type defaults. */
    private const DEFAULT_MAX_IMAGE = 8 * 1024 * 1024;
    private const DEFAULT_MAX_FILE  = 10 * 1024 * 1024;

    /**
     * Extensions that must not appear anywhere in a stored filename,
     * not even before the final one (`shell.php.jpg`): some Apache
     * handler setups execute on any matching segment.
     */
    private const SCRIPT_SEGMENT = '/^(?:php\d*|phtml|phar|pht|phps|cgi|pl|py|rb|sh|asp|aspx|jsp|htaccess|htpasswd|ini)$/i';

    public static function constraintsFor(Field $field): ?UploadConstraints
    {
        // Image fields take images; file fields take the whole safe set.
        // The Pages `images` field is a file field on every install, and
        // the editor widget on it sends WebP, so file fields include it.
        [$candidates, $defaultMax] = match ($field->type) {
            FieldType::Imageupload => [self::IMAGE_EXTENSIONS, self::DEFAULT_MAX_IMAGE],
            FieldType::Fileupload  => [array_keys(self::SAFE_TYPES), self::DEFAULT_MAX_FILE],
            default                => [[], 0],
        };
        if ($candidates === []) {
            return null;
        }

        // An explicit `acceptedExtensions` pattern (e.g. `jpe?g|png`)
        // narrows the candidates; without one the type's full set applies.
        $pattern = $field->config['acceptedExtensions'] ?? null;
        $regex = \is_string($pattern) && trim($pattern) !== ''
            ? '~^(?:' . str_replace('~', '\~', $pattern) . ')$~i'
            : null;

        $extensions = [];
        $mimes = [];
        foreach ($candidates as $extension) {
            if ($regex !== null && @preg_match($regex, $extension) !== 1) {
                continue;
            }
            $extensions[] = $extension;
            foreach (self::SAFE_TYPES[$extension] as $mime) {
                $mimes[$mime] = true;
            }
        }
        if ($extensions === []) {
            return null;
        }

        $maxSize = $field->config['maxSizeBytes'] ?? null;
        if (! \is_int($maxSize) || $maxSize < 1) {
            $maxSize = $defaultMax;
        }

        return new UploadConstraints(
            maxSizeBytes: $maxSize,
            allowedExtensions: $extensions,
            allowedMimes: array_keys($mimes),
        );
    }

    /**
     * True when any dot-separated part of the name before the final
     * extension is a script or server-config extension.
     */
    public static function hasScriptSegment(string $filename): bool
    {
        $segments = explode('.', basename(str_replace('\\', '/', $filename)));
        array_shift($segments); // the stem
        array_pop($segments);   // the final extension is checked by the allow-list
        foreach ($segments as $segment) {
            if (preg_match(self::SCRIPT_SEGMENT, trim($segment)) === 1) {
                return true;
            }
        }
        return false;
    }
}
