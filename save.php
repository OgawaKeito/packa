<?php
header('Content-Type: application/json');

// --- データベース接続設定 ---
require_once 'db_config.php';

try {
    $pdo = new PDO("mysql:host=$host;dbname=$db;charset=utf8mb4", $user, $pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // Vue.jsから送信されたJSONデータを取得
    $json = file_get_contents('php://input');
    $data = json_decode($json, true);

    // 入力の検証(件数・文字数・型)
    $bad = !is_array($data) || !isset($data['items']) || !is_array($data['items'])
        || count($data['items']) > 300
        || !in_array($data['scope'] ?? '', ['domestic', 'overseas', 'common'], true)
        || !isset($data['stay_days']) || !is_numeric($data['stay_days'])
        || $data['stay_days'] < 1 || $data['stay_days'] > 365;
    if (!$bad) {
        foreach ($data['items'] as $it) {
            if (!is_array($it) || !isset($it['item_name']) || !is_string($it['item_name'])
                || mb_strlen($it['item_name']) > 100) { $bad = true; break; }
        }
    }
    if ($bad) {
        http_response_code(400);
        echo json_encode(['error' => '入力が正しくありません。']);
        exit;
    }

    // 1. ユニークな共有ID（UUID）を生成 (8文字)
    $share_id = bin2hex(random_bytes(4));

    // トランザクション開始（親と子の不整合を防ぐ）
    $pdo->beginTransaction();

    // 2. shared_lists テーブルに旅程の基本情報を保存
    $stmt1 = $pdo->prepare("INSERT INTO shared_lists (share_id, stay_days, scope) VALUES (?, ?, ?)");
    $stmt1->execute([
        $share_id,
        (int)$data['stay_days'],
        $data['scope']
    ]);

    // 3. list_items テーブルに各アイテムのチェック状態を保存
    $stmt2 = $pdo->prepare("INSERT INTO list_items (share_id, item_name, is_checked, sort_order) VALUES (?, ?, ?, ?)");

    foreach ($data['items'] as $index => $item) { // $index を取得
        $stmt2->execute([
            $share_id,
            $item['item_name'],
            $item['checked'] ? 1 : 0,
            $index // これが並び順になります（0, 1, 2...）
        ]);
    }

    // すべて成功したら確定
    $pdo->commit();

    // 生成したIDをフロントエンドに返す
    echo json_encode([
        'status' => 'success',
        'share_id' => $share_id
    ]);

} catch (Exception $e) {
    // 途中で失敗したらやり直す
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    error_log('packa save: ' . $e->getMessage());
    echo json_encode(['error' => 'サーバーエラーが発生しました。']);
}