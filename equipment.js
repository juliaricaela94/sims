(() => {
  const qrElements = document.querySelectorAll(".eq-qr");
  const message = document.getElementById("eq-qr-message");
  const printButton = document.getElementById("eq-print");

  let qrReady = false;

  if (qrElements.length > 0) {
    if (typeof QRCode === "undefined") {
      if (message) {
        message.textContent =
          "QR generator could not load. Check vendor-js/qrcode.min.js.";
      }
    } else {
      try {
        qrElements.forEach((element) => {
          const url = new URL(
            "/scenium/equipment.php",
            window.location.origin
          );

          url.searchParams.set("unit", element.dataset.unit);

          new QRCode(element, {
            text: url.href,
            width: 160,
            height: 160,
            colorDark: "#000000",
            colorLight: "#ffffff",
            correctLevel: QRCode.CorrectLevel.M
          });
        });

        qrReady = true;
      } catch (error) {
        if (message) {
          message.textContent =
            "Unable to create the QR labels. Please reload the page.";
        }
      }
    }
  }

  if (printButton) {
    printButton.addEventListener("click", () => {
      if (!qrReady) {
        if (message) {
          message.textContent =
            "Wait until the QR labels are visible before printing.";
        }
        return;
      }

      window.print();
    });
  }
})();