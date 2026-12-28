<?php

declare(strict_types=1);

namespace Pushword\Repurpose\Service;

use Pushword\Repurpose\Model\AudioTrack;

use function Safe\file_get_contents;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\Process;

/**
 * A track's file without its tags, chapters and cover, for the exports that ship the
 * recording itself. The sound is copied, not encoded again.
 */
final readonly class AudioMetadataStripper
{
    public function __construct(
        private AudioAssetResolver $audioAssets,
        private ?string $ffmpegBinary = null,
        private float $timeout = 120,
    ) {
    }

    /**
     * @param string $name the track's key in the spec's `audio` object
     *
     * @throws AudioAssetException when the file is unusable, or ffmpeg missing: shipping
     *                             the recording with its metadata is not a fallback
     */
    public function bytes(string $name, AudioTrack $track): string
    {
        $path = 'audio.'.$name.'.media';
        $stream = $this->audioAssets->stream($name, $track);
        $binary = VideoBuilder::locate($this->ffmpegBinary)
            ?? throw new AudioAssetException('FFmpeg is required to remove the metadata of '.$track->media.'.', $path);

        $filesystem = new Filesystem();
        $directory = sys_get_temp_dir().'/pw-repurpose-audio-'.bin2hex(random_bytes(6));
        $extension = strtolower(pathinfo($track->media, \PATHINFO_EXTENSION));
        $source = $directory.'/source.'.$extension;
        $output = $directory.'/output.'.$extension;

        try {
            $filesystem->dumpFile($source, $stream);
            new Process(
                [$binary, '-y', '-i', $source, '-map', '0:a:0', '-c', 'copy', ...VideoBuilder::WITHOUT_METADATA, $output],
                timeout: $this->timeout,
            )->mustRun();

            return file_get_contents($output);
        } catch (ProcessException $processException) {
            throw new AudioAssetException('The metadata of '.$track->media.' could not be removed.', $path, $processException);
        } finally {
            fclose($stream);
            $filesystem->remove($directory);
        }
    }
}
