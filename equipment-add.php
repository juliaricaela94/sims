<?php
require __DIR__ . '/config.php';
require_role('Owner');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function equipment_add_value($name)
{
    $value = $_POST[$name] ?? '';
    return is_string($value) ? trim($value) : '';
}

$categories = [
    'Audio Systems',
    'Backline Systems',
    'Communication Systems',
    'Lighting Systems',
    'LED Wall Systems',
    'Trusses Systems',
    'Video Systems'
];

$brands = [
    'JBL', 'Shure', 'Dicolor', 'DBTech', 'Claypaky',
    'Lightsky', 'RMB', 'VMB', 'Prolift', 'Prolite'
];

if (empty($_SESSION['equipment_add_csrf'])) {
    $_SESSION['equipment_add_csrf'] = bin2hex(random_bytes(32));
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $inTransaction = false;

    try {
        if (!hash_equals(
            $_SESSION['equipment_add_csrf'],
            equipment_add_value('csrf')
        )) {
            throw new InvalidArgumentException(
                'Please refresh the page and submit again.'
            );
        }

        $name = equipment_add_value('equipment_name');
        $category = equipment_add_value('category');
        $brand = equipment_add_value('brand');
        $description = equipment_add_value('description');
        $quantityText = equipment_add_value('quantity');
        $rateText = equipment_add_value('rate');

        if ($name === '' || strlen($name) > 150) {
            throw new InvalidArgumentException(
                'Enter an equipment name/model of up to 150 characters.'
            );
        }

        if (!in_array($category, $categories, true)) {
            throw new InvalidArgumentException('Choose an equipment category.');
        }

        if (strlen($brand) > 100) {
            throw new InvalidArgumentException(
                'The brand must be no longer than 100 characters.'
            );
        }

        if (strlen($description) > 4000) {
            throw new InvalidArgumentException(
                'Keep the description within 4,000 characters.'
            );
        }

        if (
            !ctype_digit($quantityText) ||
            strlen($quantityText) > 4 ||
            (int)$quantityText < 1 ||
            (int)$quantityText > 1000
        ) {
            throw new InvalidArgumentException(
                'Enter a whole-number quantity from 1 to 1,000.'
            );
        }

        $quantity = (int)$quantityText;
        $rate = null;

        if ($rateText !== '') {
            if (
                !preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $rateText) ||
                (float)$rateText <= 0
            ) {
                throw new InvalidArgumentException(
                    'Enter a positive daily rate with up to two decimal places, '
                    . 'or leave it blank if unconfirmed.'
                );
            }

            $rate = $rateText;
        }

        $ownerId = (int)$_SESSION['user_id'];

        $db->begin_transaction();
        $inTransaction = true;

        // Check the current account, not just the submitted form.
        $account = $db->prepare(
            "SELECT role, account_status
             FROM `user`
             WHERE user_id = ?
             FOR UPDATE"
        );
        $account->execute([$ownerId]);
        $owner = $account->get_result()->fetch_assoc();

        if (
            !$owner ||
            $owner['role'] !== 'Owner' ||
            $owner['account_status'] !== 'Active'
        ) {
            throw new InvalidArgumentException(
                'Only an active Owner account can add equipment.'
            );
        }

        // Use the same equipment lock order as existing inventory operations.
        $db->query(
            "SELECT equipment_id
             FROM equipment
             ORDER BY equipment_id
             FOR UPDATE"
        )->fetch_all(MYSQLI_ASSOC);

        // This page creates a new equipment type/model.
        $duplicate = $db->prepare(
            "SELECT equipment_id
             FROM equipment
             WHERE equipment_name = ?
               AND COALESCE(brand, '') = ?
             LIMIT 1"
        );
        $duplicate->execute([$name, $brand]);

        if ($duplicate->get_result()->fetch_assoc()) {
            throw new InvalidArgumentException(
                'That equipment name and brand already exist. '
                . 'Open its existing record instead of creating a duplicate.'
            );
        }

        $insertEquipment = $db->prepare(
            "INSERT INTO equipment
             (
                 equipment_name, category, total_quantity,
                 rate, brand, description
             )
             VALUES (?, ?, ?, ?, ?, ?)"
        );

        $insertEquipment->execute([
            $name,
            $category,
            $quantity,
            $rate,
            $brand !== '' ? $brand : null,
            $description !== '' ? $description : null
        ]);

        $equipmentId = (int)$db->insert_id;

        $insertUnit = $db->prepare(
            "INSERT INTO equipment_unit
             (equipment_id, unit_number, status)
             VALUES (?, ?, 'Under Maintenance')"
        );

        $insertLog = $db->prepare(
            "INSERT INTO equipment_unit_log
             (
                 unit_id, previous_status, new_status,
                 booking_id, notes, changed_by
             )
             VALUES (
                 ?, NULL, 'Under Maintenance',
                 NULL, ?, ?
             )"
        );

        for ($number = 1; $number <= $quantity; $number++) {
            $insertUnit->execute([$equipmentId, $number]);

            $unitId = (int)$db->insert_id;

            $insertLog->execute([
                $unitId,
                'Added to inventory. Awaiting initial inspection '
                . 'and physical QR labeling.',
                $ownerId
            ]);
        }

        $db->commit();
        $inTransaction = false;

        $_SESSION['equipment_add_csrf'] = bin2hex(random_bytes(32));

        $_SESSION['equipment_message'] =
            "$name added with $quantity individual unit(s). "
            . "QR labels are ready. Units remain Under Maintenance "
            . "until inspected.";

        header('Location: /scenium/equipment.php?labels=1');
        exit;
    } catch (InvalidArgumentException $exception) {
        if ($inTransaction) {
            $db->rollback();
        }

        $error = $exception->getMessage();
    } catch (Throwable $exception) {
        if ($inTransaction) {
            $db->rollback();
        }

        error_log('Scenium add equipment: ' . $exception->getMessage());

        $error = 'Unable to add equipment. Please try again.';
    }
}
?>

<section class="booking-page">
  <header class="booking-title">
    <span class="owner-label">SCENIUM INVENTORY</span>
    <h1>Add Equipment</h1>
    <p>
      Register a new equipment type/model and its individual units.
    </p>
  </header>

  <p>
    <a href="/scenium/equipment.php" class="back-dashboard">
      ← Back to Equipment
    </a>
  </p>

  <?php if ($error !== ''): ?>
    <div class="booking-message" role="alert">
      <?= e($error) ?>
    </div>
  <?php endif; ?>

  <form method="post" class="booking-form">
    <input
      type="hidden"
      name="csrf"
      value="<?= e($_SESSION['equipment_add_csrf']) ?>"
    >

    <fieldset class="booking-section">
      <legend>Equipment Details</legend>

      <div class="booking-field">
        <label for="add-equipment-name">Equipment Name / Model</label>
        <input
          id="add-equipment-name"
          name="equipment_name"
          maxlength="150"
          value="<?= e(equipment_add_value('equipment_name')) ?>"
          placeholder="Enter the confirmed item name and model"
          required
        >
      </div>

      <div class="booking-field">
        <label for="add-equipment-category">Category</label>
        <select id="add-equipment-category" name="category" required>
          <option value="">Choose a category</option>

          <?php foreach ($categories as $category): ?>
            <option
              value="<?= e($category) ?>"
              <?= equipment_add_value('category') === $category
                  ? 'selected' : '' ?>
            >
              <?= e($category) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="booking-field">
        <label for="add-equipment-brand">Brand — Optional</label>
        <input
          id="add-equipment-brand"
          name="brand"
          list="equipment-brand-options"
          maxlength="100"
          value="<?= e(equipment_add_value('brand')) ?>"
          placeholder="Choose or type a brand"
        >

        <datalist id="equipment-brand-options">
          <?php foreach ($brands as $brand): ?>
            <option value="<?= e($brand) ?>"></option>
          <?php endforeach; ?>
        </datalist>

        <small>Leave blank if the brand is not yet confirmed.</small>
      </div>

      <div class="booking-field">
        <label for="add-equipment-quantity">Number of Units</label>
        <input
          id="add-equipment-quantity"
          type="number"
          name="quantity"
          min="1"
          max="1000"
          step="1"
          value="<?= e(equipment_add_value('quantity')) ?>"
          required
        >
        <small>
          Each unit receives its own record and QR label.
          Enter the actual count for this specific model.
        </small>
      </div>

      <div class="booking-field">
        <label for="add-equipment-rate">
          Daily Rental Rate per Unit — PHP
        </label>
        <input
          id="add-equipment-rate"
          type="number"
          name="rate"
          min="0.01"
          max="99999999.99"
          step="0.01"
          value="<?= e(equipment_add_value('rate')) ?>"
          placeholder="Leave blank if unconfirmed"
        >
        <small>
          An empty rate means price upon quotation, not free rental.
        </small>
      </div>

      <div class="booking-field">
        <label for="add-equipment-description">
          Description / Included Accessories
        </label>
        <textarea
          id="add-equipment-description"
          name="description"
          maxlength="4000"
          rows="5"
          placeholder="For a complete LED wall set, list its panel count and included accessories."
        ><?= e(equipment_add_value('description')) ?></textarea>
      </div>

      <p class="booking-help">
        New units are recorded as Under Maintenance while awaiting
        initial inspection. Maintenance Staff must inspect each unit
        before marking it Available.
      </p>

      <button type="submit">Save Equipment and Create Unit Records</button>
    </fieldset>
  </form>
</section>