<?php if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); } ?>
<div class="centerColumn" id="timeClock">
    <h1 id="timeClockHeading"><?php echo HEADING_TITLE; ?></h1>
    <p class="lead"><?php echo $zenx_tc_now->format('l, F j, Y — g:i A'); ?> (<?php echo htmlspecialchars(ZenxTimeClockManager::tzName(), ENT_QUOTES, 'UTF-8'); ?>)</p>
    <?php if ($zenx_tc_message !== '') { ?>
    <div class="alert <?php echo $zenx_tc_message_error ? 'alert-danger' : 'alert-success'; ?>" role="alert"><?php echo htmlspecialchars($zenx_tc_message, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php } ?>

    <div class="card mb-4">
        <div class="card-header"><strong><?php echo TEXT_CURRENTLY_IN; ?></strong></div>
        <div class="card-body">
            <?php if (empty($zenx_tc_currently_in)) { ?>
            <p class="mb-0"><?php echo TEXT_NOBODY_IN; ?></p>
            <?php } else { ?>
            <ul class="mb-0">
                <?php foreach ($zenx_tc_currently_in as $row) { ?>
                <li><strong><?php echo htmlspecialchars($row['employee']['name'], ENT_QUOTES, 'UTF-8'); ?></strong> — <?php echo TEXT_CLOCKED_IN_SINCE; ?> <?php echo ZenxTimeClockManager::fmtTime($row['since']); ?></li>
                <?php } ?>
            </ul>
            <?php } ?>
        </div>
    </div>

    <div class="row">
        <?php foreach ($zenx_tc_employees as $emp) {
            $in = $zenx_tc_status[(int)$emp['employee_id']] ?? null;
        ?>
        <div class="col-md-6 col-lg-4 mb-4">
            <div class="card h-100 text-center">
                <div class="card-body d-flex flex-column">
                    <h2 class="card-title"><?php echo htmlspecialchars($emp['name'], ENT_QUOTES, 'UTF-8'); ?></h2>
                    <?php if ($in !== null) { ?>
                    <p class="text-success fw-bold"><?php echo TEXT_CLOCKED_IN_SINCE; ?> <?php echo ZenxTimeClockManager::fmtTime($in['event_at']); ?></p>
                    <?php } else { ?>
                    <p class="text-muted"><?php echo TEXT_CLOCKED_OUT; ?></p>
                    <?php } ?>
                    <?php echo zen_draw_form('time_clock_' . (int)$emp['employee_id'], zen_href_link(FILENAME_TIME_CLOCK, '', 'SSL'), 'post'); ?>
                    <?php echo zen_draw_hidden_field('zenx_tc_action', 'clock'); ?>
                    <?php echo zen_draw_hidden_field('employee_id', (int)$emp['employee_id']); ?>
                    <?php if (empty($emp['has_pin'])) { ?>
                    <p class="text-muted">First time? Create your PIN (4–6 digits), confirm it, then tap the button.</p>
                    <input type="password" name="employee_pin" class="form-control form-control-lg mb-2 text-center" inputmode="numeric" autocomplete="new-password" pattern="[0-9]{4,6}" maxlength="6" placeholder="Create your PIN" aria-label="Create your PIN" required>
                    <input type="password" name="employee_pin_confirm" class="form-control form-control-lg mb-3 text-center" inputmode="numeric" autocomplete="new-password" pattern="[0-9]{4,6}" maxlength="6" placeholder="Confirm PIN" aria-label="Confirm PIN" required>
                    <?php } else { ?>
                    <input type="password" name="employee_pin" class="form-control form-control-lg mb-3 text-center" inputmode="numeric" autocomplete="off" pattern="[0-9]{4,6}" maxlength="6" placeholder="Your PIN" aria-label="Your PIN" required>
                    <?php } ?>
                    <?php if ($in !== null) { ?>
                    <?php echo zen_draw_hidden_field('clock_action', 'out'); ?>
                    <button type="submit" class="btn btn-danger btn-lg w-100 mt-auto" style="padding:1rem;font-size:1.5rem;font-weight:700;border-radius:12px;"><?php echo TEXT_CLOCK_OUT; ?></button>
                    <?php } else { ?>
                    <?php echo zen_draw_hidden_field('clock_action', 'in'); ?>
                    <button type="submit" class="btn btn-success btn-lg w-100 mt-auto" style="padding:1rem;font-size:1.5rem;font-weight:700;border-radius:12px;"><?php echo TEXT_CLOCK_IN; ?></button>
                    <?php } ?>
                    </form>
                </div>
            </div>
        </div>
        <?php } ?>
    </div>

    <p><a href="<?php echo zen_href_link('zxpos', '', 'SSL'); ?>" class="btn btn-primary btn-lg">&larr; <?php echo TEXT_BACK_TO_POS; ?></a></p>
</div>
