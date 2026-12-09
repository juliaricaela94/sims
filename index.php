<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Scenium | Sound and Light Rental</title>
    <link rel="stylesheet" href="style.css?v=packages-1">
    <link rel="stylesheet" href="home-showcase.css?v=5">
</head>
<body>
    <header class="topbar">
        <a class="brand" href="./">SCENIUM</a>
        <span class="tag">Technical Entertainment</span>
        <a class="home-login" href="login.php">Sign in</a>
    </header>



<section
    class="sc-home-showcase"
    aria-label="Scenium work slideshow"
    aria-roledescription="carousel"
>
    <div class="sc-showcase-images" aria-hidden="true">
        <img
            class="sc-showcase-image is-active"
            src="images/portfolio/10.jpg"
            alt=""
            fetchpriority="high"
        >

        <img
            class="sc-showcase-image"
            src="images/portfolio/5.jpg"
            alt=""
        >

        <img
            class="sc-showcase-image"
            src="images/portfolio/18.jpg"
            alt=""


        >
    </div>

    <div class="sc-showcase-overlay"></div>

    <div class="sc-showcase-content">
    <p class="sc-showcase-label">OUR WORK</p>

   <h2>
    <span class="sc-showcase-name">SCENIUM</span>
    <span class="sc-showcase-subtitle">Technical Entertainment</span>
</h2>

    <p class="sc-showcase-description">
        Bringing your events to life through sound,
        lighting, and stage design.
    </p>

    <a class="sc-showcase-portfolio" href="portfolio.php">
        Explore our portfolio →
    </a>
</div>

   <button
    type="button"
    class="sc-showcase-side sc-showcase-previous"
    data-showcase-prev
    aria-label="Previous photo"
>
    ‹
</button>

<button
    type="button"
    class="sc-showcase-side sc-showcase-next"
    data-showcase-next
    aria-label="Next photo"
>
    ›
</button>

<div class="sc-showcase-controls">
    <span data-showcase-count>1 / 3</span>
</div>

   <a class="sc-showcase-scroll" href="#home-details">
    <span>Discover Scenium</span>
    <span aria-hidden="true">↓</span>
</a>

</section>



      <main class="home-page" id="home-details">
        <section class="card home-hero" aria-labelledby="home-title">
            <p class="home-label">SOUND · LIGHTING · STAGE EQUIPMENT</p>
            <h1 id="home-title">Set the stage for your next event.</h1>
            <p class="home-intro">
                From the first mic check to the final spotlight, rent the
                equipment you need for your celebration, corporate program,
                or live performance.
            </p>

            <nav class="menu home-actions" aria-label="Explore rentals">
                <a href="login.php">Request a booking</a>
               <a class="home-secondary" href="#equipment">Explore packages</a>

                <a class="home-secondary" href="portfolio.php">View our portfolio</a>

            </nav>
        </section>

        <section class="scenium-packages" id="equipment"
         aria-labelledby="packages-title">

    <div class="scenium-packages-heading">
        <p class="home-label">PACKAGES AND EQUIPMENT</p>
        <h2 id="packages-title">Choose your event setup.</h2>
        <p>
            Choose a basic setup for a small party or customize the
            equipment for your event. All prices are in Philippine pesos.
        </p>
    </div>

    <div class="scenium-package-grid">

        <article class="scenium-package-card scenium-package-basic">
            <span class="scenium-package-label">FOR SMALL PARTIES</span>

            <h3>Basic Package</h3>

            <p class="scenium-package-price">
                ₱15,000–₱25,000
                <span>per rental day</span>
            </p>

            <p class="scenium-package-description">
                A smaller equipment setup tailored to the needs
                of your party.
            </p>

            <ul class="scenium-package-features">
                <li>Equipment selection based on your requirements.</li>
                <li>Final equipment and quantities confirmed with Scenium.</li>
                <li>Daily package price confirmed within the stated range.</li>
                <li>Each additional rental day is charged again.</li>
            </ul>

            <p class="scenium-package-note">
                The exact quotation depends on your requested setup.
                Equipment is subject to availability for your event schedule.
            </p>

            <a class="scenium-package-button" href="login.php">
                Sign in to request Basic
                <span aria-hidden="true">→</span>
            </a>
        </article>

        <article class="scenium-package-card scenium-package-custom">
            <span class="scenium-package-label">BUILT AROUND YOUR EVENT</span>

            <h3>Customized Package</h3>

            <p class="scenium-package-price">
                Custom pricing
                <span>based on equipment and rental days</span>
            </p>

            <p class="scenium-package-description">
                Build a setup around the equipment and quantities
                your event needs.
            </p>

            <ul class="scenium-package-features">
                <li>Select equipment from the available inventory.</li>
                <li>Choose the quantity needed for each item.</li>
                <li>Charges use each item's daily rate and quantity.</li>
                <li>Rental days are included in the total calculation.</li>
            </ul>

            <p class="scenium-package-note">
                Total = the sum of each equipment item's daily rate
                × quantity × rental days.
            </p>

            <a class="scenium-package-button" href="login.php">
                Sign in to customize
                <span aria-hidden="true">→</span>
            </a>
        </article>

    </div>

    <div class="scenium-equipment-categories">
        <h3>Equipment for your setup</h3>
        <p>
            Explore our equipment categories. Specific items and
            availability will be confirmed for your booking.
        </p>

        <ul class="scenium-category-list">
            <li>Audio Systems</li>
            <li>Backline Systems</li>
            <li>Communication Systems</li>
            <li>Lighting Systems</li>
            <li>LED Wall Systems — Big Screens</li>
            <li>Trusses Systems</li>
            <li>Video Systems</li>
        </ul>
    </div>

    <div class="scenium-equipment-brands">
        <h3>Our equipment brands</h3>

        <ul class="scenium-brand-list" aria-label="Equipment brands">
            <li>JBL</li>
            <li>Shure</li>
            <li>Dicolor</li>
            <li>DBTech</li>
            <li>Claypaky</li>
            <li>Lightsky</li>
            <li>RMB</li>
            <li>VMB</li>
            <li>Prolift</li>
            <li>Prolite</li>
        </ul>
    </div>

</section>

        <section class="card home-booking" aria-labelledby="booking-title">
            <h2 id="booking-title">Planning an event?</h2>
            <p>Choose a package or select the equipment you need.
                Submit your request at least seven days before your event.</p>

            <nav class="menu home-actions" aria-label="Booking options">
                <a href="register.php">Create a customer account</a>
                <a class="home-secondary" href="login.php">Sign in to book</a>
            </nav>

            <small>Let's gooooooooo bbs Primo</small>
        </section>
    </main>

    <footer>Scenium Technical Entertainment · Sound and Light Rental</footer>





<script>
(() => {
    async function initializeShowcase() {
        const showcase = document.querySelector('.sc-home-showcase');

        if (!showcase) return;

        const allSlides = Array.from(
            showcase.querySelectorAll('.sc-showcase-image')
        );

        const previousButton = showcase.querySelector('[data-showcase-prev]');
        const nextButton = showcase.querySelector('[data-showcase-next]');
        const count = showcase.querySelector('[data-showcase-count]');
        const content = showcase.querySelector('.sc-showcase-content');
        const scrollLink = showcase.querySelector('.sc-showcase-scroll');

        const reducedMotion = window.matchMedia(
            '(prefers-reduced-motion: reduce)'
        );

        let current = 0;
        let autoTimer = null;
        let changeTimer = null;
        let restoreTimer = null;
        let switching = false;

        function checkImage(img) {
            return new Promise(resolve => {
                if (img.complete) {
                    resolve(img.naturalWidth > 0);
                    return;
                }

                img.addEventListener(
                    'load',
                    () => resolve(true),
                    { once: true }
                );

                img.addEventListener(
                    'error',
                    () => resolve(false),
                    { once: true }
                );
            });
        }

        if (previousButton) previousButton.disabled = true;
        if (nextButton) nextButton.disabled = true;
        if (count) count.textContent = 'Loading photos…';

        const results = await Promise.all(allSlides.map(checkImage));

        const slides = allSlides.filter((slide, index) => {
            slide.hidden = !results[index];
            slide.classList.remove('is-active');
            return results[index];
        });

        function setArrowsDisabled(disabled) {
            if (previousButton) previousButton.disabled = disabled;
            if (nextButton) nextButton.disabled = disabled;
        }

        function showSlide(index) {
            if (!slides.length) return;

            current = (index + slides.length) % slides.length;

            slides.forEach((slide, slideIndex) => {
                slide.classList.toggle(
                    'is-active',
                    slideIndex === current
                );
            });

            if (count) {
                count.textContent = `${current + 1} / ${slides.length}`;
            }
        }

        function stopAutomaticPlayback() {
            window.clearTimeout(autoTimer);
            autoTimer = null;
        }

        function startAutomaticPlayback() {
            stopAutomaticPlayback();

            if (
                slides.length < 2 ||
                document.hidden ||
                reducedMotion.matches ||
                switching
            ) {
                return;
            }

            autoTimer = window.setTimeout(() => {
                showSlide(current + 1);
                startAutomaticPlayback();
            }, 7000);
        }

        function hideText() {
            if (content?.contains(document.activeElement)) {
                nextButton?.focus();
            }

            if (content) {
                content.inert = true;
                content.setAttribute('aria-hidden', 'true');
            }

            showcase.classList.add('is-viewing-gallery');
        }

        function restoreText() {
            showcase.classList.remove('is-viewing-gallery');

            if (content) {
                content.inert = false;
                content.removeAttribute('aria-hidden');
            }
        }

        function switchManually(direction) {
            if (switching || slides.length < 2) return;

            stopAutomaticPlayback();
            window.clearTimeout(changeTimer);
            window.clearTimeout(restoreTimer);

            switching = true;
            setArrowsDisabled(true);

            const textAlreadyHidden = showcase.classList.contains(
                'is-viewing-gallery'
            );

            hideText();

            /* Let the text fade before changing the photo. */
            const fadeDelay =
                reducedMotion.matches || textAlreadyHidden ? 0 : 1100;

            changeTimer = window.setTimeout(() => {
                showSlide(current + direction);

                /* Allow the photo crossfade to finish. */
                changeTimer = window.setTimeout(() => {
                    switching = false;
                    setArrowsDisabled(false);

                    /* Keep the photo clear for a moment. */
                    restoreTimer = window.setTimeout(
                        restoreText,
                        3500
                    );

                    startAutomaticPlayback();
                }, reducedMotion.matches ? 0 : 1800);
            }, fadeDelay);
        }

        previousButton?.addEventListener('click', () => {
            switchManually(-1);
        });

        nextButton?.addEventListener('click', () => {
            switchManually(1);
        });

        /*
         * Hovering or clicking an arrow no longer stops autoplay.
         * Pause only when the browser tab is hidden.
         */
        document.addEventListener('visibilitychange', () => {
            if (document.hidden) {
                stopAutomaticPlayback();
            } else {
                startAutomaticPlayback();
            }
        });

        reducedMotion.addEventListener(
            'change',
            startAutomaticPlayback
        );

       let discoverScrollFrame = null;
let cancelDiscoverScroll = null;

scrollLink?.addEventListener('click', event => {
    const target = document.getElementById('home-details');

    if (!target) return;

    event.preventDefault();

    // Stop a previous animation if the arrow is clicked again.
    cancelDiscoverScroll?.();

    const startY = window.scrollY;
    const offset = parseFloat(
        window.getComputedStyle(target).scrollMarginTop
    ) || 0;

    const maximumY = Math.max(
        0,
        document.documentElement.scrollHeight - window.innerHeight
    );

    const destinationY = Math.min(
        maximumY,
        Math.max(
            0,
            target.getBoundingClientRect().top + startY - offset
        )
    );

    const distance = destinationY - startY;

    // Respect the visitor's reduced-motion preference.
    if (reducedMotion.matches) {
        window.scrollTo({
            top: destinationY,
            behavior: 'instant'
        });
        return;
    }

    const duration = 1200;
    let startTime = null;

    // Gentle acceleration followed by gentle slowing down.
    function easeInOutCubic(progress) {
        return progress < 0.5
            ? 4 * progress * progress * progress
            : 1 - Math.pow(-2 * progress + 2, 3) / 2;
    }

    function cancelAnimation() {
        window.cancelAnimationFrame(discoverScrollFrame);
        discoverScrollFrame = null;

        window.removeEventListener('wheel', cancelAnimation);
        window.removeEventListener('touchstart', cancelAnimation);
        window.removeEventListener('keydown', handleScrollKey);

        cancelDiscoverScroll = null;
    }

    function handleScrollKey(keyEvent) {
        if ([
            'ArrowDown',
            'ArrowUp',
            'PageDown',
            'PageUp',
            'Home',
            'End',
            ' ',
            'Escape'
        ].includes(keyEvent.key)) {
            cancelAnimation();
        }
    }

    function animateScroll(timestamp) {
        if (startTime === null) {
            startTime = timestamp;
        }

        const progress = Math.min(
            (timestamp - startTime) / duration,
            1
        );

        window.scrollTo({
            top: startY + distance * easeInOutCubic(progress),
            behavior: 'instant'
        });

        if (progress < 1) {
            discoverScrollFrame = window.requestAnimationFrame(
                animateScroll
            );
        } else {
            cancelAnimation();
        }
    }

    cancelDiscoverScroll = cancelAnimation;

    // Let the visitor interrupt the animation by scrolling.
    window.addEventListener('wheel', cancelAnimation, { passive: true });
    window.addEventListener('touchstart', cancelAnimation, {
        passive: true
    });
    window.addEventListener('keydown', handleScrollKey);

    discoverScrollFrame = window.requestAnimationFrame(animateScroll);
});

        if (!slides.length) {
            if (count) count.textContent = 'Photos unavailable';
            return;
        }

        showSlide(0);
        setArrowsDisabled(slides.length < 2);
        startAutomaticPlayback();
    }

    if (document.readyState === 'loading') {
        document.addEventListener(
            'DOMContentLoaded',
            initializeShowcase,
            { once: true }
        );
    } else {
        initializeShowcase();
    }
})();
</script>








</body>
</html>