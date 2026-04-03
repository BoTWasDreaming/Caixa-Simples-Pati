<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

$db = new PDO('sqlite:banco.db');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Criação das tabelas se não existirem
$db->exec("
    CREATE TABLE IF NOT EXISTS produtos (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        nome TEXT NOT NULL,
        preco REAL NOT NULL,
        categoria TEXT NOT NULL,
        ativo INTEGER DEFAULT 1,
        criado_em DATETIME DEFAULT CURRENT_TIMESTAMP
    );

    CREATE TABLE IF NOT EXISTS vendas (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        total REAL NOT NULL,
        pagamento TEXT NOT NULL,
        observacao TEXT,
        criado_em DATETIME DEFAULT CURRENT_TIMESTAMP
    );

    CREATE TABLE IF NOT EXISTS venda_itens (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        venda_id INTEGER NOT NULL,
        produto_nome TEXT NOT NULL,
        preco_unitario REAL NOT NULL,
        quantidade INTEGER NOT NULL,
        FOREIGN KEY (venda_id) REFERENCES vendas(id)
    );
");

// Inserir produtos padrão se tabela estiver vazia
$count = $db->query("SELECT COUNT(*) FROM produtos")->fetchColumn();
if ($count == 0) {
    $db->exec("
        INSERT INTO produtos (nome, preco, categoria) VALUES
        ('Coca-Cola 350ml', 6.00, 'Bebidas'),
        ('Água Mineral', 3.00, 'Bebidas'),
        ('Suco de Laranja', 7.00, 'Bebidas'),
        ('Cerveja 600ml', 12.00, 'Bebidas'),
        ('X-Burguer', 18.00, 'Comidas'),
        ('Coxinha', 6.00, 'Comidas'),
        ('Pão de Queijo', 4.00, 'Comidas'),
        ('Pastel', 7.00, 'Comidas');
    ");
}

$method = $_SERVER['REQUEST_METHOD'];
$path = isset($_GET['rota']) ? $_GET['rota'] : '';

// ===================== PRODUTOS =====================
if ($path === 'produtos') {

    if ($method === 'GET') {
        $stmt = $db->query("SELECT * FROM produtos WHERE ativo = 1 ORDER BY categoria, nome");
        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    elseif ($method === 'POST') {
        $data = json_decode(file_get_contents('php://input'), true);
        if (empty($data['nome']) || !isset($data['preco']) || empty($data['categoria'])) {
            http_response_code(400);
            echo json_encode(['erro' => 'Campos obrigatórios: nome, preco, categoria']);
            exit();
        }
        $stmt = $db->prepare("INSERT INTO produtos (nome, preco, categoria) VALUES (?, ?, ?)");
        $stmt->execute([$data['nome'], $data['preco'], $data['categoria']]);
        echo json_encode(['id' => $db->lastInsertId(), 'mensagem' => 'Produto criado']);
    }

    elseif ($method === 'PUT') {
        $data = json_decode(file_get_contents('php://input'), true);
        if (empty($data['id'])) {
            http_response_code(400);
            echo json_encode(['erro' => 'ID obrigatório']);
            exit();
        }
        $stmt = $db->prepare("UPDATE produtos SET nome = ?, preco = ?, categoria = ? WHERE id = ?");
        $stmt->execute([$data['nome'], $data['preco'], $data['categoria'], $data['id']]);
        echo json_encode(['mensagem' => 'Produto atualizado']);
    }

    elseif ($method === 'DELETE') {
        $data = json_decode(file_get_contents('php://input'), true);
        if (empty($data['id'])) {
            http_response_code(400);
            echo json_encode(['erro' => 'ID obrigatório']);
            exit();
        }
        // Soft delete — não apaga do banco, só desativa
        $stmt = $db->prepare("UPDATE produtos SET ativo = 0 WHERE id = ?");
        $stmt->execute([$data['id']]);
        echo json_encode(['mensagem' => 'Produto removido']);
    }
}

// ===================== VENDAS =====================
elseif ($path === 'vendas') {

    if ($method === 'GET') {
        $filtro = isset($_GET['filtro']) ? $_GET['filtro'] : 'hoje';

        if ($filtro === 'hoje') {
            $where = "DATE(v.criado_em) = DATE('now', 'localtime')";
        } elseif ($filtro === 'semana') {
            $where = "v.criado_em >= DATE('now', 'localtime', '-7 days')";
        } elseif ($filtro === 'mes') {
            $where = "strftime('%Y-%m', v.criado_em) = strftime('%Y-%m', 'now', 'localtime')";
        } else {
            $where = "1=1";
        }

        $vendas = $db->query("
            SELECT v.id, v.total, v.pagamento, v.observacao,
                   strftime('%d/%m/%Y %H:%M', v.criado_em, 'localtime') as criado_em
            FROM vendas v
            WHERE $where
            ORDER BY v.id DESC
        ")->fetchAll(PDO::FETCH_ASSOC);

        foreach ($vendas as &$venda) {
            $itens = $db->prepare("SELECT * FROM venda_itens WHERE venda_id = ?");
            $itens->execute([$venda['id']]);
            $venda['itens'] = $itens->fetchAll(PDO::FETCH_ASSOC);
        }

        // Resumo
        $resumo = $db->query("
            SELECT
                COUNT(*) as quantidade,
                COALESCE(SUM(total), 0) as total,
                COALESCE(AVG(total), 0) as ticket_medio
            FROM vendas
            WHERE $where
        ")->fetch(PDO::FETCH_ASSOC);

        echo json_encode(['vendas' => $vendas, 'resumo' => $resumo]);
    }

    elseif ($method === 'POST') {
        $data = json_decode(file_get_contents('php://input'), true);

        if (empty($data['itens']) || empty($data['pagamento'])) {
            http_response_code(400);
            echo json_encode(['erro' => 'Campos obrigatórios: itens, pagamento']);
            exit();
        }

        $total = 0;
        foreach ($data['itens'] as $item) {
            $total += $item['preco_unitario'] * $item['quantidade'];
        }

        $db->beginTransaction();
        try {
            $stmt = $db->prepare("INSERT INTO vendas (total, pagamento, observacao) VALUES (?, ?, ?)");
            $stmt->execute([$total, $data['pagamento'], $data['observacao'] ?? '']);
            $venda_id = $db->lastInsertId();

            foreach ($data['itens'] as $item) {
                $stmt2 = $db->prepare("INSERT INTO venda_itens (venda_id, produto_nome, preco_unitario, quantidade) VALUES (?, ?, ?, ?)");
                $stmt2->execute([$venda_id, $item['produto_nome'], $item['preco_unitario'], $item['quantidade']]);
            }

            $db->commit();
            echo json_encode(['id' => $venda_id, 'total' => $total, 'mensagem' => 'Venda registrada']);
        } catch (Exception $e) {
            $db->rollBack();
            http_response_code(500);
            echo json_encode(['erro' => 'Erro ao registrar venda: ' . $e->getMessage()]);
        }
    }

    elseif ($method === 'DELETE') {
        $data = json_decode(file_get_contents('php://input'), true);
        if (!empty($data['id'])) {
            $db->prepare("DELETE FROM venda_itens WHERE venda_id = ?")->execute([$data['id']]);
            $db->prepare("DELETE FROM vendas WHERE id = ?")->execute([$data['id']]);
            echo json_encode(['mensagem' => 'Venda removida']);
        } elseif (!empty($data['tudo'])) {
            $db->exec("DELETE FROM venda_itens");
            $db->exec("DELETE FROM vendas");
            echo json_encode(['mensagem' => 'Histórico apagado']);
        } else {
            http_response_code(400);
            echo json_encode(['erro' => 'Informe id ou tudo=true']);
        }
    }
}

// ===================== RELATÓRIO =====================
elseif ($path === 'relatorio') {
    $por_pagamento = $db->query("
        SELECT pagamento, COUNT(*) as qtd, SUM(total) as total
        FROM vendas
        WHERE DATE(criado_em) = DATE('now', 'localtime')
        GROUP BY pagamento
    ")->fetchAll(PDO::FETCH_ASSOC);

    $por_produto = $db->query("
        SELECT vi.produto_nome, SUM(vi.quantidade) as qtd_vendida, SUM(vi.preco_unitario * vi.quantidade) as receita
        FROM venda_itens vi
        JOIN vendas v ON v.id = vi.venda_id
        WHERE DATE(v.criado_em) = DATE('now', 'localtime')
        GROUP BY vi.produto_nome
        ORDER BY qtd_vendida DESC
        LIMIT 10
    ")->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode(['por_pagamento' => $por_pagamento, 'mais_vendidos' => $por_produto]);
}

else {
    http_response_code(404);
    echo json_encode(['erro' => 'Rota não encontrada. Use: produtos, vendas, relatorio']);
}
?>
