<?php
/*
 * Public portfolio page.
 * This page does not require a login or database connection.
 */

$portfolioDirectory = __DIR__ . '/images/portfolio';
$portfolioPhotos = [];

if (is_dir($portfolioDirectory)) {
    $files = scandir($portfolioDirectory);

    if ($files !== false) {
        foreach ($files as $file) {
            $fullPath = $portfolioDirectory . '/' . $file;
            $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));

            if (
                !is_file($fullPath) ||
                !in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)
            ) {
                continue;
            }

            $imageInfo = @getimagesize($fullPath);

            if ($imageInfo === false) {
                continue;
            }

            $portfolioPhotos[] = [
                'file' => $file,
                'url' => 'images/portfolio/' . rawurlencode($file),
                'width' => (int)$imageInfo[0],
                'height' => (int)$imageInfo[1],
            ];
        }
    }
}

usort(
    $portfolioPhotos,
    static function ($first, $second) {
        return strnatcasecmp($first['file'], $second['file']);
    }
);

function portfolio_escape($value) {
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        'UTF-8'
    );
}

$totalPhotos = count($portfolioPhotos);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Portfolio | Scenium</title>

    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="portfolio.css?v=1">
</head>

<body class="sc-portfolio-page">
    <header class="topbar">
        <a class="brand" href="./">SCENIUM</a>

        <span class="tag">Technical Entertainment</span>

        <nav class="sc-portfolio-navigation" aria-label="Main navigation">
            <a href="./">Home</a>
            <a href="portfolio.php" aria-current="page">Portfolio</a>
            <a class="home-login" href="login.php">Sign in</a>
        </nav>
    </header>

    <main class="sc-portfolio-main">
        <header class="sc-portfolio-heading">
            <p class="sc-portfolio-eyebrow">OUR PORTFOLIO</p>

            <h1>See Scenium in action.</h1>

            <p class="sc-portfolio-intro">
                Explore our gallery of event setups, equipment,
                lighting, and stage arrangements.
            </p>
        </header>

        <div class="sc-portfolio-toolbar">
            <span class="sc-portfolio-filter">All Work</span>

            <p id="portfolio-count" role="status">
                <?= $totalPhotos ?> photo<?= $totalPhotos === 1 ? '' : 's' ?>
            </p>
        </div>

        <?php if ($portfolioPhotos): ?>
            <div class="sc-portfolio-gallery">
                <?php foreach ($portfolioPhotos as $index => $photo): ?>
                    <?php
                    $photoNumber = $index + 1;
                    $photoTitle = 'Scenium gallery photo ' . $photoNumber;
                    ?>

                    <figure class="sc-portfolio-item">
                        <button
                            type="button"
                            class="sc-portfolio-photo"
                            data-photo-url="<?= portfolio_escape($photo['url']) ?>"
                            data-photo-title="<?= portfolio_escape($photoTitle) ?>"
                            aria-label="Enlarge <?= portfolio_escape($photoTitle) ?>"
                        >
                            <img
                                src="<?= portfolio_escape($photo['url']) ?>"
                                alt="<?= portfolio_escape($photoTitle) ?>"
                                width="<?= $photo['width'] ?>"
                                height="<?= $photo['height'] ?>"
                                loading="<?= $index < 3 ? 'eager' : 'lazy' ?>"
                                decoding="async"
                            >
                        </button>

                        <figcaption>
                            <span>Scenium</span>
                            <span>Photo <?= $photoNumber ?></span>
                        </figcaption>
                    </figure>
                <?php endforeach; ?>
            </div>

            <div class="sc-portfolio-more">
                <button
                    type="button"
                    id="portfolio-view-more"
                    hidden
                >
                    View More Photos
                </button>
            </div>
        <?php else: ?>
            <div class="sc-portfolio-empty">
                <h2>Our gallery is coming soon.</h2>
                <p>Check back for photos of our event setups.</p>
            </div>
        <?php endif; ?>

        <section class="sc-portfolio-booking">
            <div>
                <h2>Planning your next event?</h2>
                <p>Explore your options and request a booking with Scenium.</p>
            </div>

            <a href="login.php">Request a booking →</a>
        </section>
    </main>

    <dialog
        id="portfolio-dialog"
        class="sc-portfolio-dialog"
        aria-labelledby="portfolio-dialog-title"
    >
        <div class="sc-portfolio-dialog-header">
            <h2 id="portfolio-dialog-title">Scenium gallery</h2>

            <button
                type="button"
                id="portfolio-close"
                aria-label="Close enlarged photo"
            >
                Close ✕
            </button>
        </div>

        <img id="portfolio-large-image" alt="">
    </dialog>

    <footer>
        Scenium Technical Entertainment · Sound and Light Rental
    </footer>

    <script>
    (() => {
        const items = Array.from(
            document.querySelectorAll('.sc-portfolio-item')
        );

        const moreButton = document.getElementById('portfolio-view-more');
        const count = document.getElementById('portfolio-count');
        const dialog = document.getElementById('portfolio-dialog');
        const largeImage = document.getElementById('portfolio-large-image');
        const dialogTitle = document.getElementById('portfolio-dialog-title');
        const closeButton = document.getElementById('portfolio-close');

        const pageSize = 12;
        let visibleCount = Math.min(pageSize, items.length);
        let lastOpenedButton = null;

        function updateGallery() {
            items.forEach((item, index) => {
                item.hidden = index >= visibleCount;
            });

            if (count && items.length > 0) {
                count.textContent =
                    `Showing ${visibleCount} of ${items.length} photos`;
            }

            if (moreButton) {
                moreButton.hidden = visibleCount >= items.length;
            }
        }

        updateGallery();

        moreButton?.addEventListener('click', () => {
            const firstNewItem = items[visibleCount];

            visibleCount = Math.min(
                visibleCount + pageSize,
                items.length
            );

            updateGallery();

            firstNewItem?.querySelector('button')?.focus();
        });

        document.querySelectorAll('.sc-portfolio-photo').forEach(button => {
            button.addEventListener('click', () => {
                lastOpenedButton = button;

                largeImage.src = button.dataset.photoUrl;
                largeImage.alt = button.dataset.photoTitle;
                dialogTitle.textContent = button.dataset.photoTitle;

                dialog.showModal();
            });
        });

        closeButton.addEventListener('click', () => {
            dialog.close();
        });

        dialog.addEventListener('click', event => {
            if (event.target !== dialog) {
                return;
            }

            const bounds = dialog.getBoundingClientRect();

            const outside =
                event.clientX < bounds.left ||
                event.clientX > bounds.right ||
                event.clientY < bounds.top ||
                event.clientY > bounds.bottom;

            if (outside) {
                dialog.close();
            }
        });

        dialog.addEventListener('close', () => {
            largeImage.removeAttribute('src');
            lastOpenedButton?.focus();
        });
    })();
    </script>
</body>
</html>