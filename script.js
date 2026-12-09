window.sceniumGoogleResponse = function (response) {
  const form = document.getElementById("scenium-google-form");
  const credential = document.getElementById(
    "scenium-google-credential"
  );

  if (
    !form ||
    !credential ||
    !response ||
    typeof response.credential !== "string"
  ) {
    alert("Google sign-in could not start. Please refresh and try again.");
    return;
  }

  credential.value = response.credential;
  form.submit();
};


(() => {
  function initializePage() {
    // Show or hide the login password.
    const passwordInput = document.getElementById("login-password");
    const toggleButton = document.getElementById("toggle-password");

    if (passwordInput && toggleButton) {
      toggleButton.addEventListener("click", function () {
        const showPassword = passwordInput.type === "password";

        passwordInput.type = showPassword ? "text" : "password";
        toggleButton.textContent = showPassword ? "Hide" : "Show";
        toggleButton.setAttribute(
          "aria-label",
          showPassword ? "Hide password" : "Show password"
        );
      });
    }

    // Dashboard and internal-page entrance animations.
    const path = window.location.pathname;
    const supportedPaths = [
      "/scenium/owner/",
      "/scenium/secretary/",
      "/scenium/customer/"
    ];

    if (!supportedPaths.some(prefix => path.startsWith(prefix))) {
      return;
    }

    const page = document.querySelector("main.card");

    if (!page || typeof page.animate !== "function") {
      return;
    }

    const dashboard = page.querySelector(".owner-dashboard");

    const elements = dashboard
      ? [
          dashboard.querySelector(".owner-heading"),
          ...dashboard.querySelectorAll(".owner-tile"),
          dashboard.querySelector(".owner-analytics")
        ]
      : Array.from(page.children).filter(element =>
          element.matches("h2, p, form, table, nav, section")
        );

    elements.filter(Boolean).forEach((element, index) => {
      element.animate(
        [
          { opacity: 0, translate: "0 18px" },
          { opacity: 1, translate: "0 0" }
        ],
        {
          duration: 500,
          delay: Math.min(index * 90, 360),
          easing: "cubic-bezier(0.22, 1, 0.36, 1)",
          fill: "backwards"
        }
      );
    });

    // Grow graph bars without affecting their final heights.
    page.querySelectorAll(".analytics-bar").forEach((bar, index) => {
      bar.animate(
        [
          { transform: "scaleY(0)" },
          { transform: "scaleY(1)" }
        ],
        {
          duration: 650,
          delay: 200 + index * 35,
          easing: "cubic-bezier(0.22, 1, 0.36, 1)",
          fill: "backwards"
        }
      );
    });
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", initializePage);
  } else {
    initializePage();
  }
})();