<?php

declare(strict_types=1);

namespace Pushword\Core\Command;

use Pushword\Core\Image\ImageCachePolicy;
use Pushword\Core\Image\ImageOptimizer;
use Pushword\Core\Repository\MediaRepository;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(name: 'pw:image:optimize', description: 'Optimize all images')]
final readonly class ImageOptimizerCommand
{
    public function __construct(
        private MediaRepository $mediaRepository,
        private ImageOptimizer $imageOptimizer,
        private ?ImageCachePolicy $imageCachePolicy = null,
    ) {
    }

    public function __invoke(
        #[Argument(description: 'Image name(s), comma-separated (eg: a.jpg,b.png).', name: 'media')]
        ?string $mediaName,
        InputInterface $input,
        OutputInterface $output,
    ): int {
        $io = new SymfonyStyle($input, $output);
        $medias = null !== $mediaName ? $this->mediaRepository->findByFileNameList($mediaName) : $this->mediaRepository->findAll();

        // A zero-step ProgressBar cannot render %estimated%, so it would throw here.
        if ([] === $medias) {
            $io->warning('No media to optimize.');

            return 0;
        }

        $progressBar = new ProgressBar($output, \count($medias));
        $progressBar->setMessage('');
        $progressBar->setFormat("%current%/%max% [%bar%] %percent:3s%% %elapsed:6s%/%estimated:-6s% \r\n %message%");
        $progressBar->start();

        $errors = [];
        foreach ($medias as $media) {
            if ($media->isImage()) {
                $progressBar->setMessage($media->getPath());

                try {
                    $this->imageOptimizer->optimize($media);
                } catch (Throwable $exception) {
                    $errors[] = $media->getFileName().': '.$exception->getMessage();
                }
            }

            $progressBar->advance();
        }

        $progressBar->finish();
        $this->imageCachePolicy?->prune();

        if ([] !== $errors) {
            $io->warning('Some images failed to optimize:');
            $io->listing($errors);
        }

        $output->writeln(\sprintf('<comment>:: peak memory: %.1f MB</comment>', memory_get_peak_usage(true) / 1024 / 1024));

        return 0;
    }
}
