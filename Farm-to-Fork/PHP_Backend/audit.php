<?php
require_once "db.php";
$res = $conn->query("SELECT * FROM cold_chain_logs ORDER BY id ASC");

$rows = [];
$expected_prev = "GENESIS";
$tampered_blocks = [];

while ($r = $res->fetch_assoc()) {
    $recalc = makeBlockHash(
        $r["prev_hash"], $r["device_id"], $r["carrier_id"], $r["stage"],
        $r["temp_c"], $r["humidity_rh"], $r["door_status"],
        $r["lat"], $r["lng"], $r["alert_status"]
    );
    $is_valid = ($r["prev_hash"] === $expected_prev && $r["block_hash"] === $recalc);
    $r["chain_status"] = $is_valid ? "VERIFIED" : "TAMPERED";
    if (!$is_valid) $tampered_blocks[] = "#" . $r["id"];

    $expected_prev = $r["block_hash"];
    $rows[] = $r;
}
$rows = array_reverse($rows);
$all_ok = count($tampered_blocks) === 0;
?>
<!DOCTYPE html>
<html>
<head>
  <meta charset="utf-8">
  <meta http-equiv="refresh" content="5">
  <title>Cold Chain Blockchain Audit</title>
  <style>
    body { font-family: Segoe UI, Arial, sans-serif; background: #f3f6fa; color: #1e293b; margin: 24px; }
    .top { display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px; }
    .btn { background: #0f294a; color: #fff; border: none; padding: 10px 16px; border-radius: 6px; cursor: pointer; font-weight: 600; }
    .banner { padding: 16px 20px; border-radius: 8px; color: #fff; font-weight: bold; font-size: 16px; margin-bottom: 18px; }
    .ok { background: #15803d; }
    .bad { background: #b91c1c; }
    table { width: 100%; border-collapse: collapse; background: #fff; font-size: 13px; border-radius: 8px; overflow: hidden; box-shadow: 0 2px 6px rgba(0,0,0,0.06); }
    th, td { padding: 9px 10px; border-bottom: 1px solid #e2e8f0; text-align: left; }
    th { background: #0f294a; color: #fff; }
    .tag { padding: 3px 8px; border-radius: 12px; font-weight: bold; font-size: 11px; }
    .VERIFIED { background: #dcfce7; color: #166534; }
    .TAMPERED { background: #fee2e2; color: #991b1b; }
    @media print { .btn { display: none; } body { background: #fff; margin: 0; } }
  </style>
</head>
<body>
  <div class="top">
    <h2>From Farm to Fork — Live HACCP & Blockchain Audit Ledger</h2>
    <button class="btn" onclick="window.print()">Export HACCP Audit PDF</button>
  </div>
  <div class="banner <?= $all_ok ? 'ok' : 'bad' ?>">
    <?= $all_ok
      ? "CHAIN INTEGRITY VERIFIED — All " . count($rows) . " blocks intact (Auto-refreshes every 5s)"
      : "TAMPERING DETECTED — Hash mismatch at Block(s): " . implode(", ", $tampered_blocks) ?>
  </div>
  <table>
    <tr>
      <th>Block</th><th>Time (MYT)</th><th>Carrier</th><th>Stage</th><th>Temp</th>
      <th>RH</th><th>Door</th><th>Alert</th><th>Business Action</th><th>Audit</th><th>SHA-256</th>
    </tr>
    <?php foreach (array_slice($rows, 0, 30) as $r): ?>
    <tr>
      <td>#<?= $r['id'] ?></td>
      <td><?= $r['created_at'] ?></td>
      <td><?= htmlspecialchars($r['carrier_id']) ?></td>
      <td><?= htmlspecialchars($r['stage']) ?></td>
      <td><b><?= $r['temp_c'] ?>°C</b></td>
      <td><?= $r['humidity_rh'] ?>%</td>
      <td><?= $r['door_status'] ?></td>
      <td><b><?= htmlspecialchars($r['alert_status']) ?></b></td>
      <td><?= mapBusinessAction($r['alert_status']) ?></td>
      <td><span class="tag <?= $r['chain_status'] ?>"><?= $r['chain_status'] ?></span></td>
      <td style="font-family:monospace;"><?= substr($r['block_hash'], 0, 12) ?>...</td>
    </tr>
    <?php endforeach; ?>
  </table>
</body>
</html>