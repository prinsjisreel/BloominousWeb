<?php
/**
 * BLOOMINOUS - Where PayMongo sends a customer after a RESERVATION deposit.
 *
 * Lives in templates/ next to success.php / cancel.php (the order return pages
 * PayMongo already reaches fine).
 *
 * PayMongo only accepts full https:// return links, so the app's own
 * flowerar:// link cannot be given to it directly. This public page is the
 * https link instead: it tells the customer what happened, then tries to open
 * the Bloominous app through that flowerar:// link.
 *
 *   /templates/reservation_return.php?status=success   (payment completed)
 *   /templates/reservation_return.php?status=cancel    (customer backed out)
 *
 * It shows a message only. It never marks anything as paid: the real payment
 * record is written by the PayMongo webhook / reconcile_reservation_payment.php.
 */

// Whitelist: only these two words are ever used, so nothing from the URL is printed.
$status = (($_GET['status'] ?? '') === 'success') ? 'success' : 'cancel';

$title    = $status === 'success' ? 'Payment received' : 'Payment cancelled';
$message  = $status === 'success'
    ? 'Thank you! Your deposit is being confirmed. You can go back to the Bloominous app now.'
    : 'No payment was made. You can go back to the Bloominous app and try again whenever you are ready.';
$deepLink = $status === 'success' ? 'flowerar://success' : 'flowerar://cancel';
$accent   = $status === 'success' ? '#10b981' : '#f59e0b';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars($title) ?> - Bloominous</title>
    <style>
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center;
               background: #fffbeb; font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif; color: #1f2937; }
        .card { max-width: 380px; margin: 24px; padding: 32px 28px; background: #fff; border-radius: 20px;
                box-shadow: 0 10px 30px rgba(0,0,0,.08); text-align: center; border-top: 6px solid <?= $accent ?>; }
        h1 { margin: 0 0 12px; font-size: 1.4rem; }
        p  { margin: 0 0 24px; line-height: 1.5; color: #4b5563; }
        a.btn { display: inline-block; padding: 12px 26px; border-radius: 12px; background: <?= $accent ?>;
                color: #fff; text-decoration: none; font-weight: 700; }
    </style>
</head>
<body>
    <div class="card">
        <h1><?= htmlspecialchars($title) ?></h1>
        <p><?= htmlspecialchars($message) ?></p>
        <a class="btn" href="<?= htmlspecialchars($deepLink) ?>">Open the Bloominous app</a>
    </div>
    <script>
        // Try to hand the customer straight back to the app. If the phone cannot
        // open it, the button above still works and the message stays readable.
        setTimeout(function () { window.location.href = <?= json_encode($deepLink) ?>; }, 800);
    </script>
</body>
</html>
