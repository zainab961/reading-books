<?php
declare(strict_types=1);

function notifyOwner(PDO $db, string $id): bool {
    $key = getenv('SENDGRID_API_KEY');
    $to = getenv('OWNER_EMAIL');
    $from = getenv('MAIL_FROM');
    if (!$key || !filter_var($to, FILTER_VALIDATE_EMAIL) || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $db->beginTransaction();
    try {
        $statement = $db->prepare('SELECT * FROM orders WHERE id = ? FOR UPDATE');
        $statement->execute([$id]);
        $order = $statement->fetch();
        if (!$order || $order['notified_at']) {
            $db->commit();
            return (bool) $order;
        }
        $lines = array_map(
            fn($item) => sprintf('%d × %s at $%.2f', $item['quantity'], $item['name'], $item['price'] / 100),
            json_decode($order['items'], true, 512, JSON_THROW_ON_ERROR)
        );
        $details = sprintf(
            "Order %s\nCustomer: %s <%s>\nDelivery: %s\nPayment: Due on delivery\n\n%s\nSubtotal: $%.2f\nTax: $%.2f\nTotal: $%.2f",
            $id, $order['name'], $order['email'], $order['address'], implode("\n", $lines),
            $order['subtotal'] / 100, $order['tax'] / 100, ($order['subtotal'] + $order['tax']) / 100
        );
        $request = curl_init('https://api.sendgrid.com/v3/mail/send');
        curl_setopt_array($request, [
            CURLOPT_POST => true, CURLOPT_TIMEOUT => 8, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode([
                'personalizations' => [['to' => [['email' => $to]]]],
                'from' => ['email' => $from],
                'subject' => 'New Reading Books order ' . $id,
                'content' => [['type' => 'text/plain', 'value' => $details]],
            ], JSON_THROW_ON_ERROR),
        ]);
        curl_exec($request);
        $accepted = curl_getinfo($request, CURLINFO_RESPONSE_CODE) === 202;
        if ($accepted) {
            $db->prepare('UPDATE orders SET notified_at = now() WHERE id = ?')->execute([$id]);
        }
        $db->commit();
        return $accepted;
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('Order notification failed for ' . $id);
        return false;
    }
}
