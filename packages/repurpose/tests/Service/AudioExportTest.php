<?php

declare(strict_types=1);

namespace Pushword\Repurpose\Tests\Service;

use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\Attributes\Group;
use Pushword\Core\Entity\Media;
use Pushword\Core\Repository\MediaRepository;
use Pushword\Core\Service\MediaStorageAdapter;
use Pushword\Repurpose\Model\AudioMix;
use Pushword\Repurpose\Model\AudioTrack;
use Pushword\Repurpose\Service\AudioAssetException;
use Pushword\Repurpose\Service\AudioAssetResolver;
use Pushword\Repurpose\Service\AudioMetadataStripper;
use Pushword\Repurpose\Service\CarouselFactory;
use Pushword\Repurpose\Service\FormatRegistry;
use Pushword\Repurpose\Service\MotionProjectExporter;
use Pushword\Repurpose\Service\SlideRenderer;
use Pushword\Repurpose\Service\VideoBuilder;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

#[Group('integration')]
final class AudioExportTest extends KernelTestCase
{
    private function resolver(): AudioAssetResolver
    {
        $storage = new MediaStorageAdapter(new Flysystem(new InMemoryFilesystemAdapter()), '/unused', false);
        $storage->write('voice.wav', $this->wav(4, 440, true));
        $storage->write('music.wav', $this->wav(0.5, 1000));
        $storage->write('stereo.wav', $this->wav(0.5, 1000, rightOnly: true));

        $storage->write('tagged.wav', $this->taggedWav());
        $storage->write('broken.wav', 'not a sound');

        $repository = self::createStub(MediaRepository::class);
        $repository->method('findOneByFileNameOrHistory')->willReturnCallback(static fn (string $name): ?Media => match ($name) {
            'voice.wav', 'old-voice.wav' => new Media()->setFileName('voice.wav')->setMimeType('audio/wav'),
            'music.wav', 'stereo.wav', 'missing.wav', 'tagged.wav', 'broken.wav' => new Media()->setFileName($name)->setMimeType('audio/wav'),
            'photo.mp3' => new Media()->setFileName($name)->setMimeType('image/jpeg'),
            'no-mime.wav' => new Media()->setFileName($name),
            default => null,
        });

        return new AudioAssetResolver($repository, $storage);
    }

    public function testResolverRejectsInvalidMissingAndNonAudioMedia(): void
    {
        $resolver = $this->resolver();
        self::assertSame($this->wav(4, 440, true), stream_get_contents($resolver->stream('voice', new AudioTrack('old-voice.wav'))));
        foreach (['../voice.wav', 'unknown.wav', 'missing.wav', 'photo.mp3', 'no-mime.wav'] as $filename) {
            try {
                $resolver->stream('music', new AudioTrack($filename));
                self::fail('The audio resolver accepted '.$filename);
            } catch (AudioAssetException $exception) {
                self::assertSame('audio.music.media', $exception->path);
                self::assertNotEmpty($exception->getMessage());
            }
        }
    }

    public function testMotionExportCopiesSeparateSourcesAndMixSettings(): void
    {
        self::bootKernel();
        $exporter = new MotionProjectExporter(self::getContainer()->get(SlideRenderer::class), new FormatRegistry(), new AudioMetadataStripper($this->resolver()));
        $spec = ['page' => 'x', 'network' => 'instagram', 'format' => 'story-9-16', 'slides' => [['title' => 'Audio']], 'audio' => [
            'voice' => ['media' => 'old-voice.wav', 'volume' => 0, 'fadeOut' => 0.5],
            'music' => ['media' => 'music.wav', 'fadeIn' => 1], 'ducking' => false,
        ]];
        $files = $exporter->files(new CarouselFactory()->fromArray($spec), $spec);
        self::assertSame($this->wav(4, 440, true), $files['public/audio/voice.wav']);
        self::assertSame($this->wav(0.5, 1000), $files['public/audio/music.wav']);
        $timeline = json_decode($files['timeline.json'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($timeline);
        self::assertIsArray($timeline['audio']);
        self::assertSame(['src' => 'audio/voice.wav', 'volume' => 0, 'fadeIn' => 0, 'fadeOut' => 0.5], $timeline['audio']['voice']);
        self::assertSame(['src' => 'audio/music.wav', 'volume' => 0.3, 'fadeIn' => 1, 'fadeOut' => 0], $timeline['audio']['music']);
        self::assertFalse($timeline['audio']['ducking']);
        self::assertSame($files, $exporter->files(new CarouselFactory()->fromArray($spec), $spec));
    }

    public function testAnExportedRecordingLosesItsTagsAndKeepsItsSound(): void
    {
        self::assertStringContainsString(PictureFixture::SECRET, $this->taggedWav());

        self::assertSame($this->wav(0.5, 1000), new AudioMetadataStripper($this->resolver())->bytes('voice', new AudioTrack('tagged.wav')));
    }

    public function testARecordingWhoseMetadataCannotBeRemovedIsNotExported(): void
    {
        foreach ([
            ['tagged.wav', '/nonexistent/ffmpeg-binary', 'FFmpeg is required to remove the metadata of tagged.wav.'],
            ['broken.wav', null, 'The metadata of broken.wav could not be removed.'],
        ] as [$media, $binary, $message]) {
            try {
                new AudioMetadataStripper($this->resolver(), $binary)->bytes('voice', new AudioTrack($media));
                self::fail($media.' was exported.');
            } catch (AudioAssetException $exception) {
                self::assertSame('audio.voice.media', $exception->path);
                self::assertSame($message, $exception->getMessage());
            }
        }
    }

    public function testTheWorkingCopyOfARecordingIsRemovedWhenFfmpegFails(): void
    {
        $directory = sys_get_temp_dir().'/pw-fake-ffmpeg-'.bin2hex(random_bytes(6));
        mkdir($directory);
        file_put_contents($directory.'/ffmpeg', "#!/bin/sh\nfor output; do :; done\nls \"\$(dirname \"\$output\")\" > ".$directory."/files\nprintf %s \"\$output\" > ".$directory."/output\nexit 1\n");
        chmod($directory.'/ffmpeg', 0o700);

        try {
            new AudioMetadataStripper($this->resolver(), $directory.'/ffmpeg')->bytes('voice', new AudioTrack('tagged.wav'));
            self::fail('The fake ffmpeg cannot copy.');
        } catch (AudioAssetException) {
            self::assertStringEqualsFile($directory.'/files', "source.wav\n");
            self::assertDirectoryDoesNotExist(\dirname((string) file_get_contents($directory.'/output')));
        } finally {
            new Filesystem()->remove($directory);
        }
    }

    public function testTheVideoCarriesNoMetadataFromItsSoundNorFromTheEncoder(): void
    {
        $image = PictureFixture::raw('png', 64, 64);
        $mp4 = new VideoBuilder($this->resolver())->build([$image], 64, 64, new AudioMix(new AudioTrack('tagged.wav')));

        self::assertStringContainsString('ftyp', $mp4);
        foreach ([PictureFixture::SECRET, 'Lavf', 'Lavc', 'x264'] as $trace) {
            self::assertStringNotContainsString($trace, $mp4);
        }
    }

    public function testEncodedAudioHasIndependentLevelsFadesLoopsAndSignalDrivenDucking(): void
    {
        $builder = new VideoBuilder($this->resolver());
        if (! $builder->available()) {
            $this->expectException(RuntimeException::class);
            $builder->build(['PNG'], 64, 64, new AudioMix(music: new AudioTrack('music.wav')));

            return;
        }

        $music = new AudioTrack('music.wav', 0.5);
        $plain = $this->samples($builder, new AudioMix(music: $music));
        self::assertGreaterThanOrEqual(9 * 8000, \count($plain));
        $level = $this->tone($plain, 1.5, 1000);
        self::assertEqualsWithDelta(0.2, $level, 0.015);
        self::assertEqualsWithDelta($level, $this->tone($plain, 6, 1000), 0.01, 'Short music must loop to the video end.');

        $quiet = $this->samples($builder, new AudioMix(music: new AudioTrack('music.wav', 0.25)));
        self::assertEqualsWithDelta($level / 2, $this->tone($quiet, 1.5, 1000), 0.01);
        $muted = $this->samples($builder, new AudioMix(music: new AudioTrack('music.wav', 0)));
        self::assertLessThan(0.001, $this->tone($muted, 1.5, 1000));

        $faded = $this->samples($builder, new AudioMix(music: new AudioTrack('music.wav', 0.5, 1, 1)));
        self::assertLessThan($level / 2, $this->tone($faded, 0.1, 1000));
        self::assertLessThan($level / 2, $this->tone($faded, 8.7, 1000));
        self::assertEqualsWithDelta($level, $this->tone($faded, 5, 1000), 0.01);
        $tinyFades = $this->samples($builder, new AudioMix(music: new AudioTrack('music.wav', 0.5, 0.00001, 0.00001)));
        self::assertEqualsWithDelta($level, $this->tone($tinyFades, 0.1, 1000), 0.01, 'A fade below a millisecond must neither break the filter nor stretch.');

        $voice = new AudioTrack('voice.wav');
        $ducked = $this->samples($builder, new AudioMix($voice, $music));
        $unDucked = $this->samples($builder, new AudioMix($voice, $music, false));
        self::assertLessThan($level / 3, $this->tone($ducked, 1.5, 1000), 'Music must duck while voice is audible.');
        self::assertEqualsWithDelta($level, $this->tone($unDucked, 1.5, 1000), 0.015);
        self::assertGreaterThan($level * 0.8, $this->tone($ducked, 2.7, 1000), 'Music must recover during a pause.');
        self::assertEqualsWithDelta($level, $this->tone($ducked, 6, 1000), 0.01);
        self::assertEqualsWithDelta($this->tone($unDucked, 1.5, 440), $this->tone($ducked, 1.5, 440), 0.015, 'Ducking must leave voice unchanged.');
        $mutedVoice = $this->samples($builder, new AudioMix(new AudioTrack('voice.wav', 0), $music));
        self::assertEqualsWithDelta($level, $this->tone($mutedVoice, 1.5, 1000), 0.01);
        $stereo = new AudioMix(new AudioTrack('voice.wav', 0), new AudioTrack('stereo.wav', 0.5));
        self::assertLessThan(0.001, $this->tone($this->samples($builder, $stereo), 1.5, 1000), 'A mono voice must not fold stereo music into mono.');
        self::assertEqualsWithDelta($level, $this->tone($this->samples($builder, $stereo, 1), 1.5, 1000), 0.01);
        $voiceOnly = $this->samples($builder, new AudioMix(new AudioTrack('voice.wav', 0.5, 2, 1)));
        self::assertLessThan(0.15, $this->tone($voiceOnly, 1.1, 440));
        self::assertLessThan(0.15, $this->tone($voiceOnly, 3.2, 440));
        self::assertLessThan(0.001, $this->tone($voiceOnly, 6, 440));
    }

    /** Ubuntu 22.04 ships FFmpeg 4.4, whose alimiter has no `latency` option (added in 5.1). */
    public function testFilterGraphAvoidsOptionsNewerThanFfmpeg44(): void
    {
        $directory = sys_get_temp_dir().'/pw-fake-ffmpeg-'.bin2hex(random_bytes(6));
        mkdir($directory);
        file_put_contents($directory.'/ffmpeg', "#!/bin/sh\nprintf '%s\\n' \"$@\" > ".$directory."/arguments\nexit 1\n");
        chmod($directory.'/ffmpeg', 0o700);

        try {
            new VideoBuilder($this->resolver(), $directory.'/ffmpeg')->build(['PNG'], 64, 64, new AudioMix(new AudioTrack('voice.wav'), new AudioTrack('music.wav')));
            self::fail('The fake ffmpeg cannot encode.');
        } catch (RuntimeException) {
            self::assertStringNotContainsString('latency', (string) file_get_contents($directory.'/arguments'));
        } finally {
            new Filesystem()->remove($directory);
        }
    }

    /** The music, with a title and a named marker, which ffmpeg reads as a chapter. */
    private function taggedWav(): string
    {
        $wav = $this->wav(0.5, 1000);
        $title = 'INAM'.pack('V', \strlen(PictureFixture::SECRET) + 1).PictureFixture::SECRET."\0";
        $label = 'labl'.pack('VV', \strlen(PictureFixture::SECRET) + 5, 1).PictureFixture::SECRET."\0";
        $body = substr($wav, 12)
            .'LIST'.pack('V', 4 + \strlen($title)).'INFO'.$title
            .'cue '.pack('VVVVa4VVV', 28, 1, 1, 0, 'data', 0, 0, 0)
            .'LIST'.pack('V', 4 + \strlen($label)).'adtl'.$label;

        return 'RIFF'.pack('V', 4 + \strlen($body)).'WAVE'.$body;
    }

    private function wav(float $seconds, int $frequency, bool $pauses = false, bool $rightOnly = false): string
    {
        $channels = $rightOnly ? 2 : 1;
        $pcm = '';
        for ($i = 0; $i < (int) ($seconds * 8000); ++$i) {
            $time = $i / 8000;
            $audible = ! $pauses || ($time >= 1 && $time < 2) || ($time >= 3 && $time < 3.5);
            $sample = $audible ? (int) round(sin(2 * \M_PI * $frequency * $time) * 0.4 * 32767) : 0;
            $pcm .= ($rightOnly ? pack('v', 0) : '').pack('v', $sample & 0xFFFF);
        }

        return 'RIFF'.pack('V', 36 + \strlen($pcm)).'WAVEfmt '.pack('VvvVVvv', 16, 1, $channels, 8000, 16000 * $channels, 2 * $channels, 16).'data'.pack('V', \strlen($pcm)).$pcm;
    }

    /**
     * One output channel, left by default, decoded at 8 kHz.
     *
     * @return list<float>
     */
    private function samples(VideoBuilder $builder, AudioMix $mix, int $channel = 0): array
    {
        $image = imagecreatetruecolor(64, 64);
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        $path = (string) tempnam(sys_get_temp_dir(), 'pw-audio-test-');

        try {
            file_put_contents($path, $builder->build([$png, $png, $png], 64, 64, $mix));
            $process = new Process(['ffmpeg', '-v', 'error', '-i', $path, '-vn', '-af', 'pan=mono|c0=c'.$channel, '-f', 'f32le', '-ar', '8000', 'pipe:1']);
            $process->mustRun();

            /** @var array<int, float> $samples */
            $samples = unpack('g*', $process->getOutput());

            return array_values($samples);
        } finally {
            unlink($path);
        }
    }

    /** @param list<float> $samples */
    private function tone(array $samples, float $start, int $frequency): float
    {
        $real = 0.0;
        $imaginary = 0.0;
        $offset = (int) ($start * 8000);
        for ($i = 0; $i < 1600; ++$i) {
            $angle = 2 * \M_PI * $frequency * $i / 8000;
            $real += $samples[$offset + $i] * cos($angle);
            $imaginary += $samples[$offset + $i] * sin($angle);
        }

        return 2 * sqrt($real ** 2 + $imaginary ** 2) / 1600;
    }
}
