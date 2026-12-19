<?php
session_start();
date_default_timezone_set('America/Sao_Paulo');

define('DATA_FILE', __DIR__ . '/dados_loja.json');

function initStoreData() {
    if (!file_exists(DATA_FILE)) {
        $initial = [
            'products' => [],
            'sellers' => [
                [
                    'id' => 'vend_1',
                    'name' => 'Carlos Silva (Demo)',
                    'cpf' => '000.000.000-00',
                    'role' => 'Vendedor Pleno',
                    'phone' => '(11) 99999-0000',
                    'login' => 'carlos',
                    'passwordHash' => password_hash('123', PASSWORD_DEFAULT),
                    'commissionRate' => 3.0,
                    'createdAt' => date('Y-m-d H:i:s')
                ]
            ],
            'sales' => [],
            'lastCupom' => 1000
        ];
        file_put_contents(DATA_FILE, json_encode($initial, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
    }
}

function readData() {
    initStoreData();
    $raw = file_get_contents(DATA_FILE);
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        $data = ['products' => [], 'sellers' => [], 'sales' => [], 'lastCupom' => 1000];
    }
    $data['products'] = $data['products'] ?? [];
    $data['sellers']  = $data['sellers'] ?? [];
    $data['sales']    = $data['sales'] ?? [];
    $data['lastCupom'] = $data['lastCupom'] ?? 1000;
    return $data;
}

function writeData($data) {
    $ok = @file_put_contents(DATA_FILE, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
    return $ok !== false;
}

function jsonResponse($payload, $status = 200) {
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function buildPublicState($data) {
    $currentMonth = date('Y-m');
    $companyTotalAll = 0.0;
    $companyTotalMonth = 0.0;

    foreach ($data['sales'] as $s) {
        $val = (float)($s['total'] ?? 0);
        $companyTotalAll += $val;
        if (strpos($s['createdAt'] ?? '', $currentMonth) === 0) {
            $companyTotalMonth += $val;
        }
    }

    $sellersOut = [];
    $currentSeller = null;
    $loggedId = $_SESSION['seller_id'] ?? null;

    foreach ($data['sellers'] as $sel) {
        $monthSales = 0.0;
        $monthComm = 0.0;
        $monthCount = 0;
        $allSales = 0.0;
        $allComm = 0.0;

        foreach ($data['sales'] as $s) {
            if (($s['sellerId'] ?? '') === $sel['id']) {
                $val = (float)($s['total'] ?? 0);
                $com = (float)($s['commission'] ?? 0);
                $allSales += $val;
                $allComm += $com;
                if (strpos($s['createdAt'] ?? '', $currentMonth) === 0) {
                    $monthSales += $val;
                    $monthComm += $com;
                    $monthCount++;
                }
            }
        }

        $safe = [
            'id' => $sel['id'],
            'name' => $sel['name'],
            'cpf' => $sel['cpf'] ?? '',
            'role' => $sel['role'] ?? 'Vendedor',
            'phone' => $sel['phone'] ?? '',
            'login' => $sel['login'],
            'commissionRate' => (float)($sel['commissionRate'] ?? 3.0),
            'createdAt' => $sel['createdAt'] ?? '',
            'monthSales' => round($monthSales, 2),
            'monthCommission' => round($monthComm, 2),
            'monthCount' => $monthCount,
            'allSales' => round($allSales, 2),
            'allCommission' => round($allComm, 2)
        ];
        $sellersOut[] = $safe;
        if ($loggedId && $sel['id'] === $loggedId) {
            $currentSeller = $safe;
        }
    }

    return [
        'products' => array_values($data['products']),
        'sellers' => $sellersOut,
        'sales' => array_values(array_reverse($data['sales'])),
        'currentSeller' => $currentSeller,
        'currentMonth' => $currentMonth,
        'companyTotalAll' => round($companyTotalAll, 2),
        'companyTotalMonth' => round($companyTotalMonth, 2),
        'totalSalesCount' => count($data['sales'])
    ];
}

// Roteamento da API interna
if (isset($_GET['api'])) {
    $api = $_GET['api'];
    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $data = readData();

    if ($api === 'state') {
        jsonResponse(['ok' => true, 'state' => buildPublicState($data)]);
    }

    if ($api === 'save_product') {
        $code = trim((string)($input['code'] ?? ''));
        $name = trim((string)($input['name'] ?? ''));
        $manufacturer = trim((string)($input['manufacturer'] ?? ''));
        $origin = trim((string)($input['origin'] ?? ''));
        $price = round((float)($input['price'] ?? 0), 2);
        $stock = max(0, (int)($input['stock'] ?? 0));
        $mode = $input['mode'] ?? 'upsert'; // 'upsert' ou 'entry'

        if ($code === '') {
            jsonResponse(['ok' => false, 'msg' => 'O código único (QR Code) é obrigatório.'], 400);
        }

        $foundIndex = null;
        foreach ($data['products'] as $idx => $p) {
            if ($p['code'] === $code) {
                $foundIndex = $idx;
                break;
            }
        }

        if ($foundIndex !== null && $mode === 'entry') {
            $entryQty = max(1, (int)($input['entryQty'] ?? 1));
            $data['products'][$foundIndex]['stock'] += $entryQty;
            if ($name !== '') $data['products'][$foundIndex]['name'] = $name;
            if ($manufacturer !== '') $data['products'][$foundIndex]['manufacturer'] = $manufacturer;
            if ($origin !== '') $data['products'][$foundIndex]['origin'] = $origin;
            if ($price > 0) $data['products'][$foundIndex]['price'] = $price;
            $data['products'][$foundIndex]['updatedAt'] = date('Y-m-d H:i:s');
            $msg = "Entrada registrada (+{$entryQty} un.) no produto '{$data['products'][$foundIndex]['name']}'.";
        } else {
            if ($name === '' || $manufacturer === '' || $price <= 0) {
                jsonResponse(['ok' => false, 'msg' => 'Preencha nome, fabricante e preço maior que zero.'], 400);
            }
            $record = [
                'code' => $code,
                'name' => $name,
                'manufacturer' => $manufacturer,
                'origin' => $origin !== '' ? $origin : 'Não informada',
                'price' => $price,
                'stock' => $stock,
                'updatedAt' => date('Y-m-d H:i:s')
            ];
            if ($foundIndex !== null) {
                $data['products'][$foundIndex] = $record;
                $msg = "Produto '{$name}' atualizado com sucesso!";
            } else {
                $data['products'][] = $record;
                $msg = "Produto '{$name}' cadastrado com sucesso!";
            }
        }

        if (!writeData($data)) {
            jsonResponse(['ok' => false, 'msg' => 'Erro ao gravar dados_loja.json. Verifique permissão da pasta.'], 500);
        }
        jsonResponse(['ok' => true, 'msg' => $msg, 'state' => buildPublicState($data)]);
    }

    if ($api === 'delete_product') {
        $code = trim((string)($input['code'] ?? ''));
        $data['products'] = array_values(array_filter($data['products'], fn($p) => $p['code'] !== $code));
        writeData($data);
        jsonResponse(['ok' => true, 'msg' => 'Produto removido.', 'state' => buildPublicState($data)]);
    }

    if ($api === 'save_seller') {
        $id = trim((string)($input['id'] ?? ''));
        $name = trim((string)($input['name'] ?? ''));
        $cpf = trim((string)($input['cpf'] ?? ''));
        $role = trim((string)($input['role'] ?? 'Vendedor'));
        $phone = trim((string)($input['phone'] ?? ''));
        $login = strtolower(trim((string)($input['login'] ?? '')));
        $password = (string)($input['password'] ?? '');
        $rate = (float)($input['commissionRate'] ?? 3.0);
        if ($rate <= 0) $rate = 3.0;

        if ($name === '' || $login === '') {
            jsonResponse(['ok' => false, 'msg' => 'Nome completo e login são obrigatórios.'], 400);
        }

        foreach ($data['sellers'] as $s) {
            if (strtolower($s['login']) === $login && $s['id'] !== $id) {
                jsonResponse(['ok' => false, 'msg' => 'Este login já está em uso por outro vendedor.'], 400);
            }
        }

        if ($id !== '') {
            foreach ($data['sellers'] as $idx => $s) {
                if ($s['id'] === $id) {
                    $data['sellers'][$idx]['name'] = $name;
                    $data['sellers'][$idx]['cpf'] = $cpf;
                    $data['sellers'][$idx]['role'] = $role;
                    $data['sellers'][$idx]['phone'] = $phone;
                    $data['sellers'][$idx]['login'] = $login;
                    $data['sellers'][$idx]['commissionRate'] = $rate;
                    if ($password !== '') {
                        $data['sellers'][$idx]['passwordHash'] = password_hash($password, PASSWORD_DEFAULT);
                    }
                    break;
                }
            }
            $msg = "Ficha de {$name} atualizada!";
        } else {
            if ($password === '') {
                jsonResponse(['ok' => false, 'msg' => 'Defina uma senha para o novo vendedor.'], 400);
            }
            $data['sellers'][] = [
                'id' => 'vend_' . uniqid(),
                'name' => $name,
                'cpf' => $cpf,
                'role' => $role,
                'phone' => $phone,
                'login' => $login,
                'passwordHash' => password_hash($password, PASSWORD_DEFAULT),
                'commissionRate' => $rate,
                'createdAt' => date('Y-m-d H:i:s')
            ];
            $msg = "Vendedor {$name} cadastrado com comissão de {$rate}%!";
        }

        writeData($data);
        jsonResponse(['ok' => true, 'msg' => $msg, 'state' => buildPublicState($data)]);
    }

    if ($api === 'login') {
        $login = strtolower(trim((string)($input['login'] ?? '')));
        $password = (string)($input['password'] ?? '');

        foreach ($data['sellers'] as $s) {
            if (strtolower($s['login']) === $login && password_verify($password, $s['passwordHash'])) {
                $_SESSION['seller_id'] = $s['id'];
                jsonResponse(['ok' => true, 'msg' => "Bem-vindo(a), {$s['name']}!", 'state' => buildPublicState($data)]);
            }
        }
        jsonResponse(['ok' => false, 'msg' => 'Login ou senha inválidos.'], 401);
    }

    if ($api === 'logout') {
        unset($_SESSION['seller_id']);
        jsonResponse(['ok' => true, 'state' => buildPublicState($data)]);
    }

    if ($api === 'finish_sale') {
        $sellerId = $_SESSION['seller_id'] ?? null;
        if (!$sellerId) {
            jsonResponse(['ok' => false, 'msg' => 'Faça login como vendedor para finalizar a venda.'], 401);
        }

        $seller = null;
        foreach ($data['sellers'] as $s) {
            if ($s['id'] === $sellerId) {
                $seller = $s;
                break;
            }
        }
        if (!$seller) {
            jsonResponse(['ok' => false, 'msg' => 'Vendedor não encontrado. Faça login novamente.'], 401);
        }

        $itemsIn = $input['items'] ?? [];
        if (!is_array($itemsIn) || count($itemsIn) === 0) {
            jsonResponse(['ok' => false, 'msg' => 'Adicione pelo menos 1 produto à venda.'], 400);
        }

        $discount = max(0, round((float)($input['discount'] ?? 0), 2));
        $addition = max(0, round((float)($input['addition'] ?? 0), 2));
        $paymentMethod = trim((string)($input['paymentMethod'] ?? 'PIX'));
        $received = max(0, round((float)($input['received'] ?? 0), 2));

        $subtotal = 0.0;
        $totalQty = 0;
        $saleItems = [];

        // Validar estoque e calcular subtotal no servidor
        foreach ($itemsIn as $it) {
            $code = trim((string)($it['code'] ?? ''));
            $qty = max(1, (int)($it['qty'] ?? 1));
            $foundIdx = null;
            foreach ($data['products'] as $idx => $p) {
                if ($p['code'] === $code) {
                    $foundIdx = $idx;
                    break;
                }
            }
            if ($foundIdx === null) {
                jsonResponse(['ok' => false, 'msg' => "Produto com código '{$code}' não encontrado."], 404);
            }
            if ($data['products'][$foundIdx]['stock'] < $qty) {
                $disp = $data['products'][$foundIdx]['stock'];
                $pname = $data['products'][$foundIdx]['name'];
                jsonResponse(['ok' => false, 'msg' => "Estoque insuficiente para '{$pname}'. Disponível: {$disp} un."], 400);
            }

            $unitPrice = (float)$data['products'][$foundIdx]['price'];
            $lineTotal = round($unitPrice * $qty, 2);
            $subtotal += $lineTotal;
            $totalQty += $qty;

            $saleItems[] = [
                'code' => $code,
                'name' => $data['products'][$foundIdx]['name'],
                'manufacturer' => $data['products'][$foundIdx]['manufacturer'],
                'origin' => $data['products'][$foundIdx]['origin'] ?? '',
                'qty' => $qty,
                'unitPrice' => $unitPrice,
                'lineTotal' => $lineTotal
            ];
        }

        // Dar baixa no estoque
        foreach ($saleItems as $si) {
            foreach ($data['products'] as $idx => $p) {
                if ($p['code'] === $si['code']) {
                    $data['products'][$idx]['stock'] -= $si['qty'];
                    $data['products'][$idx]['updatedAt'] = date('Y-m-d H:i:s');
                    break;
                }
            }
        }

        $total = max(0, round($subtotal - $discount + $addition, 2));
        if ($received <= 0 && $paymentMethod !== 'Dinheiro') {
            $received = $total;
        }
        if ($paymentMethod === 'Dinheiro' && $received < $total) {
            $received = $total;
        }
        $change = max(0, round($received - $total, 2));

        $rate = (float)($seller['commissionRate'] ?? 3.0);
        $commission = round($total * ($rate / 100), 2);

        $data['lastCupom'] = ($data['lastCupom'] ?? 1000) + 1;
        $cupomNum = str_pad((string)$data['lastCupom'], 6, '0', STR_PAD_LEFT);

        $sale = [
            'id' => 'venda_' . uniqid(),
            'cupom' => $cupomNum,
            'createdAt' => date('Y-m-d H:i:s'),
            'sellerId' => $seller['id'],
            'sellerName' => $seller['name'],
            'sellerLogin' => $seller['login'],
            'commissionRate' => $rate,
            'commission' => $commission,
            'items' => $saleItems,
            'totalQty' => $totalQty,
            'subtotal' => round($subtotal, 2),
            'discount' => $discount,
            'addition' => $addition,
            'total' => $total,
            'paymentMethod' => $paymentMethod,
            'received' => $received,
            'change' => $change
        ];

        $data['sales'][] = $sale;
        writeData($data);

        jsonResponse([
            'ok' => true,
            'msg' => "Venda #{$cupomNum} finalizada com sucesso!",
            'sale' => $sale,
            'state' => buildPublicState($data)
        ]);
    }

    jsonResponse(['ok' => false, 'msg' => 'Endpoint inválido.'], 404);
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Desafio 5 – Sistema Corporativo | Eletrônicos</title>
<script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
<style>
:root{
  --red:#dc2626;
  --red-dark:#b91c1c;
  --navy:#163461;
  --navy-dark:#0f2547;
  --blue:#2563eb;
  --blue-soft:#eff6ff;
  --blue-card:#f0f6ff;
  --bg:#f1f5f9;
  --card:#ffffff;
  --line:#e2e8f0;
  --text:#0f172a;
  --muted:#64748b;
  --ok:#16a34a;
  --ok-bg:#dcfce7;
  --warn:#d97706;
  --warn-bg:#fef3c7;
  --bad:#dc2626;
  --bad-bg:#fee2e2;
  --radius:16px;
}
*{box-sizing:border-box}
body{
  margin:0;
  font-family:"Segoe UI",system-ui,-apple-system,Roboto,Arial,sans-serif;
  background:var(--bg);
  color:var(--text);
  min-height:100vh;
}

/* Topo Corporativo */
.topbar{
  background:linear-gradient(135deg,var(--red),var(--red-dark));
  color:#fff;
  padding:18px 20px 26px;
  position:relative;
  box-shadow:0 8px 24px rgba(185,28,28,.22);
}
.topbar-inner{
  max-width:1240px;
  margin:0 auto;
  display:flex;
  align-items:center;
  justify-content:space-between;
  gap:16px;
  flex-wrap:wrap;
}
.brand h1{margin:0;font-size:clamp(1.35rem,3vw,1.9rem);letter-spacing:-.4px}
.brand p{margin:4px 0 0;font-size:.9rem;opacity:.9}
.seller-pill{
  display:flex;
  align-items:center;
  gap:10px;
  background:rgba(255,255,255,.16);
  border:1px solid rgba(255,255,255,.28);
  padding:8px 14px;
  border-radius:999px;
  backdrop-filter:blur(8px);
  font-size:.86rem;
}
.seller-pill button{
  border:0;
  background:#fff;
  color:var(--red-dark);
  font-weight:700;
  font-size:.78rem;
  padding:5px 10px;
  border-radius:999px;
  cursor:pointer;
}

/* Navegação das 3 Interfaces */
.tabs-wrap{
  max-width:1240px;
  margin:-16px auto 20px;
  padding:0 16px;
  position:relative;
  z-index:5;
}
.tabs{
  display:grid;
  grid-template-columns:repeat(3,1fr);
  gap:10px;
  background:#fff;
  padding:8px;
  border-radius:16px;
  box-shadow:0 10px 28px rgba(15,23,42,.08);
  border:1px solid var(--line);
}
.tab-btn{
  border:1px solid transparent;
  background:transparent;
  padding:12px 14px;
  border-radius:12px;
  font-size:.92rem;
  font-weight:600;
  color:var(--muted);
  cursor:pointer;
  transition:.2s;
  display:flex;
  align-items:center;
  justify-content:center;
  gap:8px;
}
.tab-btn:hover{background:#f8fafc;color:var(--text)}
.tab-btn.active{
  background:var(--navy);
  color:#fff;
  box-shadow:0 6px 16px rgba(22,52,97,.26);
}

.container{
  max-width:1240px;
  margin:0 auto;
  padding:0 16px 48px;
}
.view{display:none}
.view.active{display:block;animation:fadeIn .25s ease}
@keyframes fadeIn{from{opacity:0;transform:translateY(6px)}to{opacity:1;transform:none}}

/* Grid e Cards */
.grid-2{display:grid;grid-template-columns:420px 1fr;gap:20px;align-items:start}
.grid-pdv{display:grid;grid-template-columns:1fr 390px;gap:20px;align-items:start}
.card{
  background:var(--card);
  border:1px solid var(--line);
  border-radius:var(--radius);
  padding:20px;
  box-shadow:0 6px 20px rgba(15,23,42,.04);
}
.card-title{
  display:flex;
  align-items:center;
  justify-content:space-between;
  gap:10px;
  margin:0 0 14px;
  font-size:1.08rem;
  font-weight:700;
}

/* Formulários e Botões */
.field{margin-bottom:12px}
.field label{
  display:block;
  font-size:.82rem;
  font-weight:600;
  color:var(--muted);
  margin-bottom:5px;
}
.row-2{display:grid;grid-template-columns:1fr 1fr;gap:10px}
input[type=text],input[type=number],input[type=password],select{
  width:100%;
  padding:11px 12px;
  border-radius:10px;
  border:1px solid #cbd5e1;
  font-size:.94rem;
  color:var(--text);
  background:#fff;
  transition:.2s;
}
input:focus,select:focus{
  outline:none;
  border-color:var(--blue);
  box-shadow:0 0 0 3px rgba(37,99,235,.15);
}
.btn{
  border:0;
  border-radius:10px;
  padding:11px 16px;
  font-size:.92rem;
  font-weight:600;
  cursor:pointer;
  transition:.2s;
  display:inline-flex;
  align-items:center;
  justify-content:center;
  gap:8px;
}
.btn-primary{background:var(--navy);color:#fff}
.btn-primary:hover{background:var(--navy-dark)}
.btn-blue{background:var(--blue);color:#fff}
.btn-blue:hover{background:#1d4ed8}
.btn-ok{background:var(--ok);color:#fff}
.btn-danger{background:var(--bad-bg);color:var(--bad)}
.btn-ghost{background:#f1f5f9;color:var(--text);border:1px solid #cbd5e1}
.btn-sm{padding:7px 11px;font-size:.8rem;border-radius:8px}
.btn-full{width:100%}
.btn:disabled{opacity:.5;cursor:not-allowed}

/* Área da Câmera QR Code */
.scanner-box{
  background:#0b1324;
  border-radius:14px;
  padding:12px;
  margin-bottom:14px;
  color:#e2e8f0;
  border:1px solid #1e293b;
}
.scanner-head{
  display:flex;
  align-items:center;
  justify-content:space-between;
  gap:8px;
  flex-wrap:wrap;
  margin-bottom:10px;
}
.scanner-head span{font-size:.84rem;font-weight:600}
.reader-target{
  width:100%;
  min-height:40px;
  border-radius:10px;
  overflow:hidden;
  background:#020617;
}
.cam-controls{display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-top:8px}
.cam-controls select{flex:1;min-width:140px;padding:7px 10px;font-size:.82rem;background:#1e293b;color:#fff;border-color:#334155}
.scan-note{font-size:.76rem;color:#94a3b8;margin-top:6px;line-height:1.35}

/* Tabelas */
.table-wrap{overflow-x:auto}
table{width:100%;border-collapse:collapse;font-size:.88rem}
th,td{padding:11px 10px;text-align:left;border-bottom:1px solid var(--line)}
th{font-size:.76rem;text-transform:uppercase;letter-spacing:.4px;color:var(--muted);background:#f8fafc}
tr:hover td{background:#f8fafc}
.badge{
  display:inline-flex;
  align-items:center;
  padding:3px 9px;
  border-radius:999px;
  font-size:.75rem;
  font-weight:700;
}
.b-ok{background:var(--ok-bg);color:var(--ok)}
.b-warn{background:var(--warn-bg);color:var(--warn)}
.b-bad{background:var(--bad-bg);color:var(--bad)}
.b-blue{background:var(--blue-soft);color:var(--blue)}
.code-chip{
  font-family:ui-monospace,SFMono-Regular,Consolas,monospace;
  background:#f1f5f9;
  border:1px solid #cbd5e1;
  padding:2px 7px;
  border-radius:6px;
  font-size:.8rem;
}

/* Mockup PDV (inspirado na imagem do Desafio 5) */
.pos-panel{
  background:#fff;
  border:1px solid var(--line);
  border-radius:18px;
  padding:18px;
  box-shadow:0 12px 30px rgba(15,23,42,.08);
  position:sticky;
  top:16px;
}
.pos-total-box{
  background:var(--blue-card);
  border:1px solid #dbeafe;
  border-radius:14px;
  padding:16px;
  margin-bottom:14px;
}
.pos-total-box small{
  display:block;
  font-size:.74rem;
  font-weight:700;
  color:var(--muted);
  letter-spacing:.6px;
  text-transform:uppercase;
}
.pos-total-val{
  font-size:2.2rem;
  font-weight:800;
  color:var(--navy);
  margin-top:4px;
  letter-spacing:-.5px;
}
.pos-mini-grid{
  display:grid;
  grid-template-columns:1fr 1fr;
  gap:10px;
  margin-bottom:16px;
}
.mini-stat{
  border:1px solid var(--line);
  border-radius:12px;
  padding:10px 12px;
  background:#fff;
}
.mini-stat small{display:block;font-size:.75rem;color:var(--muted);margin-bottom:3px}
.mini-stat strong{font-size:1rem;color:var(--text)}
.mini-stat.green strong{color:var(--ok)}
.mini-stat.red strong{color:var(--red)}
.mini-stat input{
  padding:4px 6px;
  font-size:.9rem;
  font-weight:700;
  margin-top:2px;
  border:1px dashed #cbd5e1;
}

.pay-label{
  font-size:.74rem;
  font-weight:700;
  color:var(--muted);
  text-transform:uppercase;
  letter-spacing:.6px;
  margin-bottom:8px;
}
.pay-methods{
  display:grid;
  grid-template-columns:repeat(4,1fr);
  gap:8px;
  margin-bottom:14px;
}
.pay-btn{
  border:1px solid var(--line);
  background:#fff;
  border-radius:12px;
  padding:10px 4px;
  font-size:.78rem;
  font-weight:600;
  color:var(--muted);
  cursor:pointer;
  display:flex;
  flex-direction:column;
  align-items:center;
  gap:4px;
  transition:.18s;
}
.pay-btn span{font-size:1.15rem}
.pay-btn.active{
  border:2px solid var(--blue);
  background:var(--blue-soft);
  color:var(--navy);
}
.received-wrap{margin-bottom:14px}
.exact-pill{
  margin-top:6px;
  border:1px solid #bfdbfe;
  background:var(--blue-soft);
  color:var(--blue);
  font-weight:700;
  font-size:.78rem;
  padding:4px 10px;
  border-radius:8px;
  cursor:pointer;
}
.finish-btn{
  width:100%;
  padding:15px;
  border-radius:12px;
  border:0;
  background:var(--navy);
  color:#fff;
  font-size:1rem;
  font-weight:700;
  cursor:pointer;
  display:flex;
  align-items:center;
  justify-content:center;
  gap:10px;
  box-shadow:0 10px 22px rgba(22,52,97,.28);
}
.finish-btn:hover:not(:disabled){background:var(--navy-dark)}
.finish-btn:disabled{opacity:.45;cursor:not-allowed}
.kbd{
  background:rgba(255,255,255,.18);
  padding:2px 7px;
  border-radius:6px;
  font-size:.74rem;
}

/* Métricas do Vendedor / Empresa */
.kpi-grid{
  display:grid;
  grid-template-columns:repeat(3,1fr);
  gap:12px;
  margin-bottom:18px;
}
.kpi{
  background:#fff;
  border:1px solid var(--line);
  border-radius:14px;
  padding:14px 16px;
}
.kpi small{display:block;font-size:.78rem;color:var(--muted)}
.kpi strong{display:block;font-size:1.4rem;margin-top:4px;color:var(--navy)}
.kpi.comm strong{color:var(--ok)}

/* Toast & Modal Cupom Fiscal */
.toast{
  position:fixed;
  bottom:20px;
  right:20px;
  z-index:60;
  background:#0f172a;
  color:#fff;
  padding:12px 18px;
  border-radius:12px;
  font-size:.9rem;
  box-shadow:0 12px 30px rgba(0,0,0,.28);
  display:none;
}
.toast.show{display:block;animation:fadeIn .2s}
.toast.err{background:var(--red-dark)}

.modal-ov{
  position:fixed;
  inset:0;
  background:rgba(15,23,42,.65);
  z-index:50;
  display:none;
  align-items:center;
  justify-content:center;
  padding:16px;
}
.modal-ov.open{display:flex}
.receipt{
  background:#fffbeb;
  border:1px dashed #94a3b8;
  width:100%;
  max-width:400px;
  max-height:90vh;
  overflow:auto;
  border-radius:12px;
  padding:20px;
  font-family:ui-monospace,SFMono-Regular,Consolas,monospace;
  font-size:.82rem;
  color:#1e293b;
  box-shadow:0 24px 48px rgba(0,0,0,.35);
}
.receipt h3{margin:0;text-align:center;font-size:1rem}
.receipt .center{text-align:center}
.receipt hr{border:0;border-top:1px dashed #94a3b8;margin:10px 0}
.receipt-row{display:flex;justify-content:space-between;gap:8px;margin:3px 0}

@media (max-width:960px){
  .grid-2,.grid-pdv{grid-template-columns:1fr}
  .kpi-grid{grid-template-columns:1fr}
}
@media (max-width:600px){
  .tabs{grid-template-columns:1fr}
  .row-2{grid-template-columns:1fr}
}
@media print{
  body *{visibility:hidden}
  #receiptModal,#receiptModal *{visibility:visible}
  #receiptModal{position:absolute;inset:0;background:#fff;padding:0}
  .no-print{display:none !important}
}
</style>
</head>
<body>

<header class="topbar">
  <div class="topbar-inner">
    <div class="brand">
      <h1>⚡ Desafio 5 – Sistema Corporativo</h1>
      <p>Controle de Produtos, Estoque, Vendedores (3%) e Vendas com QR Code</p>
    </div>
    <div class="seller-pill" id="sellerStatusPill">
      <span id="sellerStatusTxt">Nenhum vendedor logado</span>
      <button type="button" id="btnTopLogin" onclick="goTab('sales')">Fazer Login</button>
    </div>
  </div>
</header>

<div class="tabs-wrap">
  <nav class="tabs">
    <button type="button" class="tab-btn active" data-tab="products" onclick="goTab('products')">📦 Interface 1: Produtos</button>
    <button type="button" class="tab-btn" data-tab="sellers" onclick="goTab('sellers')">👤 Interface 2: Vendedores</button>
    <button type="button" class="tab-btn" data-tab="sales" onclick="goTab('sales')">🛒 Interface 3: Sistema de Venda</button>
  </nav>
</div>

<main class="container">

  <!-- ==================== INTERFACE 1: PRODUTOS ==================== -->
  <section id="view-products" class="view active">
    <div class="grid-2">
      <div class="card">
        <h2 class="card-title">📷 Leitura QR Code & Cadastro</h2>

        <div class="scanner-box">
          <div class="scanner-head">
            <span>Câmera (Entrada / Cadastro pelo QR Code)</span>
            <button type="button" class="btn btn-blue btn-sm" id="btnToggleProdCam" onclick="toggleScanner('product')">Ativar Câmera</button>
          </div>
          <div id="qr-reader-product" class="reader-target"></div>
          <div class="cam-controls">
            <select id="prodCamSelect" aria-label="Selecionar câmera"></select>
          </div>
          <div class="scan-note">Aponte para o QR Code da folha do professor. Se o código já existir, o sistema prepara a <b>entrada de estoque</b> automaticamente.</div>
        </div>

        <form id="productForm" onsubmit="saveProduct(event)">
          <div class="field">
            <label for="pCode">Código Único (QR Code da folha) *</label>
            <div style="display:flex;gap:8px">
              <input type="text" id="pCode" required placeholder="Leia na câmera ou digite o código">
              <button type="button" class="btn btn-ghost btn-sm" onclick="lookupProductByCode()">Buscar</button>
            </div>
          </div>

          <div id="entryBanner" style="display:none;background:#dcfce7;border:1px solid #86efac;color:#166534;padding:10px;border-radius:10px;font-size:.82rem;margin-bottom:12px">
            <strong>Produto encontrado no sistema!</strong> Você pode adicionar entrada no estoque abaixo ou editar os dados.
            <div style="display:flex;gap:8px;align-items:center;margin-top:8px">
              <input type="number" id="pEntryQty" min="1" value="1" style="width:90px;padding:6px">
              <button type="button" class="btn btn-ok btn-sm" onclick="registerStockEntry()">+ Dar Entrada (QR)</button>
            </div>
          </div>

          <div class="field">
            <label for="pName">Nome do Produto Eletrônico *</label>
            <input type="text" id="pName" required placeholder="Ex.: Fone Bluetooth TWS, Cabo USB-C">
          </div>

          <div class="row-2">
            <div class="field">
              <label for="pManufacturer">Fabricante *</label>
              <input type="text" id="pManufacturer" required placeholder="Ex.: Samsung, JBL, Xiaomi">
            </div>
            <div class="field">
              <label for="pOrigin">Origem do Produto</label>
              <input type="text" id="pOrigin" placeholder="Ex.: Coreia do Sul, China, Brasil">
            </div>
          </div>

          <div class="row-2">
            <div class="field">
              <label for="pPrice">Preço Unitário (R$) *</label>
              <input type="number" id="pPrice" step="0.01" min="0.01" required placeholder="0,00">
            </div>
            <div class="field">
              <label for="pStock">Qtd. em Estoque *</label>
              <input type="number" id="pStock" min="0" required value="10">
            </div>
          </div>

          <div style="display:flex;gap:8px;margin-top:6px">
            <button type="submit" class="btn btn-primary" style="flex:1">💾 Salvar Produto</button>
            <button type="button" class="btn btn-ghost" onclick="resetProductForm()">Limpar</button>
          </div>
        </form>
      </div>

      <div class="card">
        <div class="card-title">
          <span>📋 Estoque de Produtos (<span id="prodCount">0</span>)</span>
          <input type="text" id="prodSearch" placeholder="Filtrar por código, nome ou fabricante..." style="max-width:260px;padding:8px 10px;font-size:.84rem" oninput="renderProducts()">
        </div>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>QR Code</th>
                <th>Produto</th>
                <th>Fabricante / Origem</th>
                <th>Preço</th>
                <th>Estoque</th>
                <th>Ações</th>
              </tr>
            </thead>
            <tbody id="productsTableBody"></tbody>
          </table>
        </div>
      </div>
    </div>
  </section>

  <!-- ==================== INTERFACE 2: VENDEDORES ==================== -->
  <section id="view-sellers" class="view">
    <div class="grid-2">
      <div class="card">
        <h2 class="card-title">🪪 Ficha de Funcionário (Vendedor)</h2>
        <form id="sellerForm" onsubmit="saveSeller(event)">
          <input type="hidden" id="sId">
          <div class="field">
            <label for="sName">Nome Completo *</label>
            <input type="text" id="sName" required placeholder="Ex.: Maria Oliveira">
          </div>
          <div class="row-2">
            <div class="field">
              <label for="sCpf">CPF / Matrícula</label>
              <input type="text" id="sCpf" placeholder="000.000.000-00">
            </div>
            <div class="field">
              <label for="sPhone">Telefone</label>
              <input type="text" id="sPhone" placeholder="(00) 90000-0000">
            </div>
          </div>
          <div class="row-2">
            <div class="field">
              <label for="sRole">Cargo</label>
              <input type="text" id="sRole" value="Vendedor(a)">
            </div>
            <div class="field">
              <label for="sRate">Comissão (%)</label>
              <input type="number" id="sRate" step="0.1" min="0.5" value="3.0" readonly title="Taxa padrão da loja: 3%">
            </div>
          </div>
          <div class="row-2">
            <div class="field">
              <label for="sLogin">Login de Acesso *</label>
              <input type="text" id="sLogin" required placeholder="Ex.: maria" autocomplete="off">
            </div>
            <div class="field">
              <label for="sPass">Senha <span id="sPassHint">*</span></label>
              <input type="password" id="sPass" placeholder="Senha para acessar vendas" autocomplete="new-password">
            </div>
          </div>
          <div style="display:flex;gap:8px">
            <button type="submit" class="btn btn-primary" style="flex:1">💾 Salvar Ficha do Vendedor</button>
            <button type="button" class="btn btn-ghost" onclick="resetSellerForm()">Novo</button>
          </div>
        </form>
      </div>

      <div class="card">
        <h2 class="card-title">👥 Vendedores Cadastrados & Comissão (3% no mês)</h2>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Vendedor / Ficha</th>
                <th>Login</th>
                <th>Vendas no Mês</th>
                <th>Comissão Acumulada (3%)</th>
                <th>Ação</th>
              </tr>
            </thead>
            <tbody id="sellersTableBody"></tbody>
          </table>
        </div>
      </div>
    </div>
  </section>

  <!-- ==================== INTERFACE 3: SISTEMA DE VENDA ==================== -->
  <section id="view-sales" class="view">

    <!-- Tela de Login do Vendedor -->
    <div id="salesLoginCard" class="card" style="max-width:440px;margin:24px auto">
      <h2 class="card-title">🔐 Login do Vendedor (Baixa & Vendas)</h2>
      <p style="font-size:.88rem;color:var(--muted);margin-top:0">Entre com seu login e senha cadastrados na Interface 2 para registrar vendas e acumular 3% de comissão.</p>
      <form onsubmit="doLogin(event)">
        <div class="field">
          <label for="loginUser">Login</label>
          <input type="text" id="loginUser" required placeholder="Digite seu login">
        </div>
        <div class="field">
          <label for="loginPass">Senha</label>
          <input type="password" id="loginPass" required placeholder="Digite sua senha">
        </div>
        <button type="submit" class="btn btn-primary btn-full">Entrar no Sistema de Vendas</button>
      </form>
      <p style="font-size:.78rem;color:var(--muted);margin:12px 0 0;text-align:center">
        Conta inicial de teste: login <b>carlos</b> · senha <b>123</b> (ou cadastre outro na Interface 2)
      </p>
    </div>

    <!-- Área Logada de Vendas -->
    <div id="salesWorkspace" style="display:none">
      <div class="kpi-grid">
        <div class="kpi">
          <small>Minhas Vendas no Mês (<span id="kpiSellerName">—</span>)</small>
          <strong id="kpiMyMonthSales">R$ 0,00</strong>
        </div>
        <div class="kpi comm">
          <small>Minha Comissão Acumulada no Mês (3%)</small>
          <strong id="kpiMyMonthComm">R$ 0,00</strong>
        </div>
        <div class="kpi">
          <small>Total Faturado pela Empresa (Geral / Mês)</small>
          <strong id="kpiCompanyTotal">R$ 0,00</strong>
        </div>
      </div>

      <div class="grid-pdv">
        <!-- Esquerda: Leitor QR Code + Carrinho + Histórico -->
        <div>
          <div class="card" style="margin-bottom:20px">
            <h2 class="card-title">📷 Leitura de Saída (QR Code) & Itens da Venda</h2>

            <div class="scanner-box">
              <div class="scanner-head">
                <span>Ler QR Code do produto para adicionar à venda</span>
                <button type="button" class="btn btn-blue btn-sm" id="btnToggleSaleCam" onclick="toggleScanner('sale')">Ativar Câmera</button>
              </div>
              <div id="qr-reader-sale" class="reader-target"></div>
              <div class="cam-controls">
                <select id="saleCamSelect" aria-label="Selecionar câmera de venda"></select>
              </div>
            </div>

            <div style="display:flex;gap:8px;margin-bottom:14px;flex-wrap:wrap">
              <input type="text" id="saleManualCode" placeholder="Ou digite/leia o código QR aqui e aperte Enter" style="flex:1;min-width:200px" onkeydown="if(event.key==='Enter'){event.preventDefault();addCodeToCart(this.value);this.value=''}">
              <button type="button" class="btn btn-primary" onclick="const i=document.getElementById('saleManualCode');addCodeToCart(i.value);i.value=''">+ Adicionar</button>
              <select id="saleQuickSelect" style="max-width:230px" onchange="if(this.value){addCodeToCart(this.value);this.value=''}">
                <option value="">Selecionar da lista...</option>
              </select>
            </div>

            <div class="table-wrap">
              <table>
                <thead>
                  <tr>
                    <th>QR / Produto</th>
                    <th>Unitário</th>
                    <th>Qtd.</th>
                    <th>Subtotal</th>
                    <th></th>
                  </tr>
                </thead>
                <tbody id="cartBody"></tbody>
              </table>
            </div>
          </div>

          <!-- Histórico / Gestão de Vendas -->
          <div class="card">
            <div class="card-title">
              <span>🧾 Gestão & Histórico de Vendas</span>
              <select id="salesFilter" style="max-width:210px;padding:7px 10px;font-size:.82rem" onchange="renderSalesHistory()">
                <option value="mine">Minhas vendas</option>
                <option value="all">Todas da empresa</option>
              </select>
            </div>
            <div class="table-wrap">
              <table>
                <thead>
                  <tr>
                    <th>Cupom</th>
                    <th>Data/Hora</th>
                    <th>Vendedor</th>
                    <th>Pgto</th>
                    <th>Total</th>
                    <th>Comissão (3%)</th>
                    <th>Fiscal</th>
                  </tr>
                </thead>
                <tbody id="salesHistoryBody"></tbody>
              </table>
            </div>
          </div>
        </div>

        <!-- Direita: Painel PDV igual ao mockup da imagem -->
        <aside class="pos-panel">
          <div class="pos-total-box">
            <small>Total da Venda</small>
            <div class="pos-total-val" id="posTotalDisplay">R$ 0,00</div>
          </div>

          <div class="pos-mini-grid">
            <div class="mini-stat">
              <small>🛒 Itens</small>
              <strong id="posItemsCount">0</strong>
            </div>
            <div class="mini-stat red">
              <small>🏷️ Desconto (R$)</small>
              <input type="number" id="posDiscount" min="0" step="0.01" value="0.00" oninput="recalcPos()">
            </div>
            <div class="mini-stat green">
              <small>➕ Acréscimo (R$)</small>
              <input type="number" id="posAddition" min="0" step="0.01" value="0.00" oninput="recalcPos()">
            </div>
            <div class="mini-stat">
              <small>🪙 Troco</small>
              <strong id="posChangeDisplay">R$ 0,00</strong>
            </div>
          </div>

          <div class="pay-label">Forma de Pagamento</div>
          <div class="pay-methods">
            <button type="button" class="pay-btn" data-pay="Dinheiro" onclick="selectPay('Dinheiro')"><span>💵</span>Dinheiro</button>
            <button type="button" class="pay-btn active" data-pay="PIX" onclick="selectPay('PIX')"><span>💠</span>PIX</button>
            <button type="button" class="pay-btn" data-pay="Cartão" onclick="selectPay('Cartão')"><span>💳</span>Cartão</button>
            <button type="button" class="pay-btn" data-pay="Outros" onclick="selectPay('Outros')"><span>⋯</span>Outros</button>
          </div>

          <div class="received-wrap">
            <label for="posReceived" class="pay-label" style="display:block">Valor Recebido (R$)</label>
            <input type="number" id="posReceived" min="0" step="0.01" value="0.00" oninput="recalcPos()">
            <button type="button" class="exact-pill" id="btnExactAmount" onclick="setExactReceived()">R$ 0,00</button>
          </div>

          <button type="button" class="finish-btn" id="btnFinishSale" onclick="finishSale()" disabled>
            ✓ Finalizar Venda <span class="kbd">F10</span>
          </button>
        </aside>
      </div>
    </div>
  </section>

</main>

<!-- Modal do Cupom Fiscal Fictício -->
<div class="modal-ov" id="receiptModal">
  <div class="receipt" id="receiptContent"></div>
</div>

<div class="toast" id="toast"></div>

<script>
const STATE = {
  products: [],
  sellers: [],
  sales: [],
  currentSeller: null,
  companyTotalAll: 0,
  companyTotalMonth: 0,
  cart: [],
  payMethod: 'PIX'
};

const brl = n => Number(n || 0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' }[c]));

function toast(msg, isErr = false) {
  const el = document.getElementById('toast');
  el.textContent = msg;
  el.className = 'toast show' + (isErr ? ' err' : '');
  clearTimeout(el._t);
  el._t = setTimeout(() => el.classList.remove('show'), 3600);
}

function beep() {
  try {
    const ctx = new (window.AudioContext || window.webkitAudioContext)();
    const osc = ctx.createOscillator();
    const gain = ctx.createGain();
    osc.type = 'sine';
    osc.frequency.value = 1150;
    gain.gain.value = 0.08;
    osc.connect(gain);
    gain.connect(ctx.destination);
    osc.start();
    setTimeout(() => { osc.stop(); ctx.close(); }, 90);
  } catch (e) {}
}

async function api(endpoint, payload = null) {
  const opts = payload
    ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) }
    : { method: 'GET' };
  const res = await fetch(`?api=${encodeURIComponent(endpoint)}`, opts);
  const data = await res.json();
  if (!res.ok || !data.ok) {
    throw new Error(data.msg || 'Erro ao comunicar com o servidor.');
  }
  return data;
}

function applyState(st) {
  STATE.products = st.products || [];
  STATE.sellers = st.sellers || [];
  STATE.sales = st.sales || [];
  STATE.currentSeller = st.currentSeller || null;
  STATE.companyTotalAll = st.companyTotalAll || 0;
  STATE.companyTotalMonth = st.companyTotalMonth || 0;
  renderAll();
}

async function loadState() {
  try {
    const res = await api('state');
    applyState(res.state);
  } catch (e) {
    toast(e.message, true);
  }
}

// ==================== NAVEGAÇÃO ====================
function goTab(tab) {
  stopScanner();
  document.querySelectorAll('.tab-btn').forEach(b => b.classList.toggle('active', b.dataset.tab === tab));
  document.querySelectorAll('.view').forEach(v => v.classList.remove('active'));
  document.getElementById(`view-${tab}`).classList.add('active');
}

// ==================== SCANNER DE CÂMERA (CELULAR / WEBCAM) ====================
let scannerInstance = null;
let scannerMode = null;
let lastScanCode = '';
let lastScanAt = 0;

async function populateCameras(selectId) {
  if (typeof Html5Qrcode === 'undefined') return;
  try {
    const cams = await Html5Qrcode.getCameras();
    const sel = document.getElementById(selectId);
    if (!cams || !cams.length) {
      sel.innerHTML = '<option value="">Nenhuma câmera encontrada</option>';
      return;
    }
    // Prefere câmera traseira no celular
    cams.sort((a, b) => (/back|traseira|environment/i.test(b.label) ? 1 : 0) - (/back|traseira|environment/i.test(a.label) ? 1 : 0));
    sel.innerHTML = cams.map(c => `<option value="${esc(c.id)}">${esc(c.label || 'Câmera')}</option>`).join('');
  } catch (e) {}
}

async function stopScanner() {
  if (scannerInstance) {
    try {
      if (scannerInstance.isScanning) await scannerInstance.stop();
      scannerInstance.clear();
    } catch (e) {}
    scannerInstance = null;
  }
  scannerMode = null;
  document.getElementById('btnToggleProdCam').textContent = 'Ativar Câmera';
  document.getElementById('btnToggleSaleCam').textContent = 'Ativar Câmera';
}

async function toggleScanner(mode) {
  if (scannerMode === mode) {
    await stopScanner();
    return;
  }
  await stopScanner();

  if (typeof Html5Qrcode === 'undefined') {
    toast('Biblioteca de QR Code indisponível (verifique sua internet).', true);
    return;
  }

  if (!window.isSecureContext) {
    toast('A câmera exige HTTPS ou localhost. Use localhost/HTTPS ou digite o código manualmente.', true);
  }

  const targetId = mode === 'product' ? 'qr-reader-product' : 'qr-reader-sale';
  const selectId = mode === 'product' ? 'prodCamSelect' : 'saleCamSelect';
  const btnId = mode === 'product' ? 'btnToggleProdCam' : 'btnToggleSaleCam';

  await populateCameras(selectId);
  const camId = document.getElementById(selectId).value;

  scannerInstance = new Html5Qrcode(targetId);
  scannerMode = mode;
  document.getElementById(btnId).textContent = 'Parar Câmera';

  const config = { fps: 10, qrbox: { width: 220, height: 220 } };
  const cameraConstraint = camId ? camId : { facingMode: 'environment' };

  try {
    await scannerInstance.start(
      cameraConstraint,
      config,
      decodedText => {
        const now = Date.now();
        const clean = decodedText.trim();
        if (!clean) return;
        if (clean === lastScanCode && now - lastScanAt < 1800) return;
        lastScanCode = clean;
        lastScanAt = now;
        beep();
        if (mode === 'product') onProductQrScanned(clean);
        else onSaleQrScanned(clean);
      },
      () => {}
    );
  } catch (err) {
    toast('Não foi possível abrir a câmera: ' + (err.message || err), true);
    await stopScanner();
  }
}

// ==================== INTERFACE 1: PRODUTOS ====================
function onProductQrScanned(code) {
  document.getElementById('pCode').value = code;
  lookupProductByCode(true);
}

function lookupProductByCode(fromCamera = false) {
  const code = document.getElementById('pCode').value.trim();
  const prod = STATE.products.find(p => p.code === code);
  const banner = document.getElementById('entryBanner');
  if (prod) {
    document.getElementById('pName').value = prod.name;
    document.getElementById('pManufacturer').value = prod.manufacturer;
    document.getElementById('pOrigin').value = prod.origin || '';
    document.getElementById('pPrice').value = prod.price;
    document.getElementById('pStock').value = prod.stock;
    banner.style.display = 'block';
    toast(fromCamera ? `QR lido: ${prod.name} (pronto para dar entrada!)` : `Produto '${prod.name}' carregado.`);
  } else {
    banner.style.display = 'none';
    if (fromCamera) {
      document.getElementById('pName').focus();
      toast(`Novo código QR lido (${code}). Preencha os dados para cadastrar.`);
    }
  }
}

async function saveProduct(e) {
  e.preventDefault();
  try {
    const res = await api('save_product', {
      mode: 'upsert',
      code: document.getElementById('pCode').value.trim(),
      name: document.getElementById('pName').value.trim(),
      manufacturer: document.getElementById('pManufacturer').value.trim(),
      origin: document.getElementById('pOrigin').value.trim(),
      price: document.getElementById('pPrice').value,
      stock: document.getElementById('pStock').value
    });
    applyState(res.state);
    resetProductForm();
    toast(res.msg);
  } catch (err) {
    toast(err.message, true);
  }
}

async function registerStockEntry() {
  const code = document.getElementById('pCode').value.trim();
  const qty = parseInt(document.getElementById('pEntryQty').value, 10) || 1;
  if (!code) return;
  try {
    const res = await api('save_product', {
      mode: 'entry',
      code,
      entryQty: qty
    });
    applyState(res.state);
    lookupProductByCode(false);
    toast(res.msg);
  } catch (err) {
    toast(err.message, true);
  }
}

function editProduct(code) {
  document.getElementById('pCode').value = code;
  lookupProductByCode(false);
  window.scrollTo({ top: 0, behavior: 'smooth' });
}

async function deleteProduct(code) {
  if (!confirm(`Remover o produto de código "${code}"?`)) return;
  try {
    const res = await api('delete_product', { code });
    applyState(res.state);
    toast(res.msg);
  } catch (err) {
    toast(err.message, true);
  }
}

function resetProductForm() {
  document.getElementById('productForm').reset();
  document.getElementById('pStock').value = 10;
  document.getElementById('entryBanner').style.display = 'none';
}

function renderProducts() {
  const q = (document.getElementById('prodSearch').value || '').toLowerCase();
  const list = STATE.products.filter(p =>
    p.code.toLowerCase().includes(q) ||
    p.name.toLowerCase().includes(q) ||
    p.manufacturer.toLowerCase().includes(q)
  );
  document.getElementById('prodCount').textContent = STATE.products.length;
  const tbody = document.getElementById('productsTableBody');
  if (!list.length) {
    tbody.innerHTML = '<tr><td colspan="6" style="text-align:center;color:var(--muted);padding:24px">Nenhum produto cadastrado ainda. Leia o QR Code da folha para começar.</td></tr>';
    return;
  }
  tbody.innerHTML = list.map(p => {
    const badgeCls = p.stock <= 0 ? 'b-bad' : (p.stock <= 3 ? 'b-warn' : 'b-ok');
    return `
      <tr>
        <td><span class="code-chip">${esc(p.code)}</span></td>
        <td><strong>${esc(p.name)}</strong></td>
        <td>${esc(p.manufacturer)}<br><small style="color:var(--muted)">${esc(p.origin || '')}</small></td>
        <td><strong>${brl(p.price)}</strong></td>
        <td><span class="badge ${badgeCls}">${p.stock} un.</span></td>
        <td>
          <button type="button" class="btn btn-ghost btn-sm" onclick="editProduct('${esc(p.code)}')">Editar / Entrada</button>
          <button type="button" class="btn btn-danger btn-sm" onclick="deleteProduct('${esc(p.code)}')">✕</button>
        </td>
      </tr>`;
  }).join('');

  // Atualiza também o select rápido do PDV
  const sel = document.getElementById('saleQuickSelect');
  sel.innerHTML = '<option value="">Selecionar produto da lista...</option>' +
    STATE.products.map(p => `<option value="${esc(p.code)}">${esc(p.name)} (${p.stock} un.) - ${brl(p.price)}</option>`).join('');
}

// ==================== INTERFACE 2: VENDEDORES ====================
async function saveSeller(e) {
  e.preventDefault();
  try {
    const res = await api('save_seller', {
      id: document.getElementById('sId').value,
      name: document.getElementById('sName').value.trim(),
      cpf: document.getElementById('sCpf').value.trim(),
      phone: document.getElementById('sPhone').value.trim(),
      role: document.getElementById('sRole').value.trim(),
      commissionRate: document.getElementById('sRate').value,
      login: document.getElementById('sLogin').value.trim(),
      password: document.getElementById('sPass').value
    });
    applyState(res.state);
    resetSellerForm();
    toast(res.msg);
  } catch (err) {
    toast(err.message, true);
  }
}

function editSeller(id) {
  const s = STATE.sellers.find(x => x.id === id);
  if (!s) return;
  document.getElementById('sId').value = s.id;
  document.getElementById('sName').value = s.name;
  document.getElementById('sCpf').value = s.cpf || '';
  document.getElementById('sPhone').value = s.phone || '';
  document.getElementById('sRole').value = s.role || 'Vendedor';
  document.getElementById('sRate').value = s.commissionRate || 3;
  document.getElementById('sLogin').value = s.login;
  document.getElementById('sPass').value = '';
  document.getElementById('sPassHint').textContent = '(deixe vazio para manter)';
  window.scrollTo({ top: 0, behavior: 'smooth' });
}

function resetSellerForm() {
  document.getElementById('sellerForm').reset();
  document.getElementById('sId').value = '';
  document.getElementById('sRate').value = '3.0';
  document.getElementById('sRole').value = 'Vendedor(a)';
  document.getElementById('sPassHint').textContent = '*';
}

function renderSellers() {
  const tbody = document.getElementById('sellersTableBody');
  if (!STATE.sellers.length) {
    tbody.innerHTML = '<tr><td colspan="5" style="text-align:center;color:var(--muted)">Nenhum vendedor cadastrado.</td></tr>';
    return;
  }
  tbody.innerHTML = STATE.sellers.map(s => `
    <tr>
      <td>
        <strong>${esc(s.name)}</strong><br>
        <small style="color:var(--muted)">${esc(s.role)} · CPF: ${esc(s.cpf || '—')} · ${esc(s.phone || '—')}</small>
      </td>
      <td><span class="code-chip">${esc(s.login)}</span></td>
      <td><strong>${brl(s.monthSales)}</strong><br><small style="color:var(--muted)">${s.monthCount} venda(s)</small></td>
      <td><span class="badge b-ok">${brl(s.monthCommission)} (${s.commissionRate}%)</span></td>
      <td><button type="button" class="btn btn-ghost btn-sm" onclick="editSeller('${esc(s.id)}')">Editar Ficha</button></td>
    </tr>
  `).join('');
}

// ==================== INTERFACE 3: LOGIN & PDV ====================
async function doLogin(e) {
  e.preventDefault();
  try {
    const res = await api('login', {
      login: document.getElementById('loginUser').value.trim(),
      password: document.getElementById('loginPass').value
    });
    document.getElementById('loginPass').value = '';
    applyState(res.state);
    toast(res.msg);
  } catch (err) {
    toast(err.message, true);
  }
}

async function doLogout() {
  await stopScanner();
  const res = await api('logout');
  STATE.cart = [];
  applyState(res.state);
  toast('Sessão do vendedor encerrada.');
}

function onSaleQrScanned(code) {
  addCodeToCart(code);
}

function addCodeToCart(rawCode) {
  const code = String(rawCode || '').trim();
  if (!code) return;
  const prod = STATE.products.find(p => p.code === code);
  if (!prod) {
    toast(`Produto com código "${code}" não está cadastrado na Interface 1.`, true);
    return;
  }
  if (prod.stock <= 0) {
    toast(`Produto "${prod.name}" está sem estoque!`, true);
    return;
  }

  const existing = STATE.cart.find(item => item.code === code);
  if (existing) {
    if (existing.qty + 1 > prod.stock) {
      toast(`Estoque máximo atingido para "${prod.name}" (${prod.stock} un.).`, true);
      return;
    }
    existing.qty += 1;
  } else {
    STATE.cart.push({ code: prod.code, qty: 1 });
  }
  toast(`+1 ${prod.name} adicionado à venda.`);
  renderCart();
}

function changeCartQty(code, delta) {
  const item = STATE.cart.find(i => i.code === code);
  const prod = STATE.products.find(p => p.code === code);
  if (!item || !prod) return;
  const next = item.qty + delta;
  if (next <= 0) {
    STATE.cart = STATE.cart.filter(i => i.code !== code);
  } else if (next > prod.stock) {
    toast(`Estoque máximo disponível: ${prod.stock} un.`, true);
    return;
  } else {
    item.qty = next;
  }
  renderCart();
}

function selectPay(method) {
  STATE.payMethod = method;
  document.querySelectorAll('.pay-btn').forEach(b => b.classList.toggle('active', b.dataset.pay === method));
  const total = getPosTotal();
  if (method !== 'Dinheiro') {
    document.getElementById('posReceived').value = total.toFixed(2);
  }
  recalcPos();
}

function setExactReceived() {
  document.getElementById('posReceived').value = getPosTotal().toFixed(2);
  recalcPos();
}

function getPosTotal() {
  let subtotal = 0;
  for (const item of STATE.cart) {
    const p = STATE.products.find(x => x.code === item.code);
    if (p) subtotal += Number(p.price) * item.qty;
  }
  const disc = Math.max(0, parseFloat(document.getElementById('posDiscount').value) || 0);
  const add = Math.max(0, parseFloat(document.getElementById('posAddition').value) || 0);
  return Math.max(0, subtotal - disc + add);
}

function renderCart() {
  const tbody = document.getElementById('cartBody');
  if (!STATE.cart.length) {
    tbody.innerHTML = '<tr><td colspan="5" style="text-align:center;color:var(--muted);padding:20px">Nenhum item na venda. Leia o QR Code para adicionar produtos.</td></tr>';
  } else {
    tbody.innerHTML = STATE.cart.map(item => {
      const p = STATE.products.find(x => x.code === item.code);
      if (!p) return '';
      const sub = Number(p.price) * item.qty;
      return `
        <tr>
          <td><strong>${esc(p.name)}</strong><br><span class="code-chip">${esc(p.code)}</span> <small style="color:var(--muted)">(${p.stock} disp.)</small></td>
          <td>${brl(p.price)}</td>
          <td>
            <div style="display:flex;align-items:center;gap:6px">
              <button type="button" class="btn btn-ghost btn-sm" onclick="changeCartQty('${esc(p.code)}',-1)">−</button>
              <strong>${item.qty}</strong>
              <button type="button" class="btn btn-ghost btn-sm" onclick="changeCartQty('${esc(p.code)}',1)">+</button>
            </div>
          </td>
          <td><strong>${brl(sub)}</strong></td>
          <td><button type="button" class="btn btn-danger btn-sm" onclick="changeCartQty('${esc(p.code)}',-9999)">✕</button></td>
        </tr>`;
    }).join('');
  }

  const total = getPosTotal();
  if (STATE.payMethod !== 'Dinheiro') {
    document.getElementById('posReceived').value = total.toFixed(2);
  }
  recalcPos();
}

function recalcPos() {
  const totalQty = STATE.cart.reduce((acc, i) => acc + i.qty, 0);
  const total = getPosTotal();
  const received = Math.max(0, parseFloat(document.getElementById('posReceived').value) || 0);
  const change = Math.max(0, received - total);

  document.getElementById('posItemsCount').textContent = totalQty;
  document.getElementById('posTotalDisplay').textContent = brl(total);
  document.getElementById('posChangeDisplay').textContent = brl(change);
  document.getElementById('btnExactAmount').textContent = brl(total);
  document.getElementById('btnFinishSale').disabled = !(STATE.currentSeller && STATE.cart.length > 0);
}

async function finishSale() {
  if (!STATE.currentSeller || !STATE.cart.length) return;
  try {
    const res = await api('finish_sale', {
      items: STATE.cart,
      discount: parseFloat(document.getElementById('posDiscount').value) || 0,
      addition: parseFloat(document.getElementById('posAddition').value) || 0,
      paymentMethod: STATE.payMethod,
      received: parseFloat(document.getElementById('posReceived').value) || 0
    });
    STATE.cart = [];
    document.getElementById('posDiscount').value = '0.00';
    document.getElementById('posAddition').value = '0.00';
    document.getElementById('posReceived').value = '0.00';
    applyState(res.state);
    toast(res.msg);
    openReceipt(res.sale);
  } catch (err) {
    toast(err.message, true);
  }
}

function openReceipt(sale) {
  if (!sale) return;
  const itemsHtml = sale.items.map(it => `
    <div style="margin:5px 0">
      <div><strong>${esc(it.name)}</strong> [${esc(it.code)}]</div>
      <div class="receipt-row">
        <span>${it.qty} un x ${brl(it.unitPrice)} (${esc(it.manufacturer)})</span>
        <span>${brl(it.lineTotal)}</span>
      </div>
    </div>
  `).join('');

  document.getElementById('receiptContent').innerHTML = `
    <h3>⚡ ELETROCORP ELETRÔNICOS LTDA</h3>
    <div class="center">CNPJ: 12.345.678/0001-99 · CUPOM FISCAL FICTÍCIO</div>
    <div class="center"><strong>DOCUMENTO AUXILIAR DE VENDA Nº ${esc(sale.cupom)}</strong></div>
    <hr>
    <div class="receipt-row"><span>Data/Hora:</span><span>${esc(sale.createdAt)}</span></div>
    <div class="receipt-row"><span>Vendedor:</span><span>${esc(sale.sellerName)}</span></div>
    <hr>
    ${itemsHtml}
    <hr>
    <div class="receipt-row"><span>Qtd. Total de Itens:</span><span>${sale.totalQty}</span></div>
    <div class="receipt-row"><span>Subtotal:</span><span>${brl(sale.subtotal)}</span></div>
    <div class="receipt-row"><span>Desconto:</span><span>- ${brl(sale.discount)}</span></div>
    <div class="receipt-row"><span>Acréscimo:</span><span>+ ${brl(sale.addition)}</span></div>
    <div class="receipt-row" style="font-size:1rem;font-weight:800;margin-top:6px"><span>TOTAL A PAGAR:</span><span>${brl(sale.total)}</span></div>
    <hr>
    <div class="receipt-row"><span>Forma de Pagamento:</span><span>${esc(sale.paymentMethod)}</span></div>
    <div class="receipt-row"><span>Valor Recebido:</span><span>${brl(sale.received)}</span></div>
    <div class="receipt-row"><span>Troco:</span><span>${brl(sale.change)}</span></div>
    <hr>
    <div class="center" style="font-size:.74rem;color:#475569">
      Comissão gerada ao vendedor (${sale.commissionRate}%): ${brl(sale.commission)}<br>
      Obrigado pela preferência! Volte sempre.
    </div>
    <div class="no-print" style="display:flex;gap:8px;margin-top:14px">
      <button type="button" class="btn btn-primary" style="flex:1" onclick="window.print()">🖨️ Imprimir</button>
      <button type="button" class="btn btn-ghost" style="flex:1" onclick="closeReceipt()">Fechar</button>
    </div>
  `;
  document.getElementById('receiptModal').classList.add('open');
}

function closeReceipt() {
  document.getElementById('receiptModal').classList.remove('open');
}

function openReceiptById(saleId) {
  const s = STATE.sales.find(x => x.id === saleId);
  if (s) openReceipt(s);
}

function renderSalesArea() {
  const logged = STATE.currentSeller;
  const pillTxt = document.getElementById('sellerStatusTxt');
  const pillBtn = document.getElementById('btnTopLogin');

  if (logged) {
    pillTxt.textContent = `Logado: ${logged.name} (${logged.commissionRate}% comissão)`;
    pillBtn.textContent = 'Sair';
    pillBtn.onclick = doLogout;

    document.getElementById('salesLoginCard').style.display = 'none';
    document.getElementById('salesWorkspace').style.display = 'block';

    document.getElementById('kpiSellerName').textContent = logged.name;
    document.getElementById('kpiMyMonthSales').textContent = brl(logged.monthSales);
    document.getElementById('kpiMyMonthComm').textContent = brl(logged.monthCommission);
    document.getElementById('kpiCompanyTotal').textContent = `${brl(STATE.companyTotalAll)} (${brl(STATE.companyTotalMonth)} mês)`;
    renderCart();
    renderSalesHistory();
  } else {
    pillTxt.textContent = 'Nenhum vendedor logado';
    pillBtn.textContent = 'Fazer Login';
    pillBtn.onclick = () => goTab('sales');

    document.getElementById('salesLoginCard').style.display = 'block';
    document.getElementById('salesWorkspace').style.display = 'none';
  }
}

function renderSalesHistory() {
  const tbody = document.getElementById('salesHistoryBody');
  const filter = document.getElementById('salesFilter').value;
  const loggedId = STATE.currentSeller ? STATE.currentSeller.id : null;
  const list = filter === 'mine' && loggedId
    ? STATE.sales.filter(s => s.sellerId === loggedId)
    : STATE.sales;

  if (!list.length) {
    tbody.innerHTML = '<tr><td colspan="7" style="text-align:center;color:var(--muted);padding:18px">Nenhuma venda registrada ainda.</td></tr>';
    return;
  }
  tbody.innerHTML = list.map(s => `
    <tr>
      <td><span class="code-chip">#${esc(s.cupom)}</span></td>
      <td>${esc(s.createdAt)}</td>
      <td>${esc(s.sellerName)}</td>
      <td><span class="badge b-blue">${esc(s.paymentMethod)}</span></td>
      <td><strong>${brl(s.total)}</strong></td>
      <td><span class="badge b-ok">${brl(s.commission)}</span></td>
      <td><button type="button" class="btn btn-ghost btn-sm" onclick="openReceiptById('${esc(s.id)}')">🧾 Cupom</button></td>
    </tr>
  `).join('');
}

function renderAll() {
  renderProducts();
  renderSellers();
  renderSalesArea();
}

// Atalho F10 para Finalizar Venda (igual ao botão da imagem)
document.addEventListener('keydown', e => {
  if (e.key === 'F10') {
    const salesActive = document.getElementById('view-sales').classList.contains('active');
    if (salesActive && STATE.currentSeller && STATE.cart.length > 0) {
      e.preventDefault();
      finishSale();
    }
  }
});

loadState();
</script>
</body>
</html>