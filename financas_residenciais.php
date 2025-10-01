<?php
// financas_residenciais.php
// Conversão do app para PHP (cálculos server-side)

// ---------- Helpers ----------
function parse_money_br($str) {
    if ($str === null) return 0.0;
    $str = trim((string)$str);
    if ($str === '') return 0.0;
    $str = str_replace([' ', "\u{00A0}"], '', $str);
    $str = str_replace('.', '', $str);     // milhares
    $str = str_replace(',', '.', $str);    // centavos
    if (!is_numeric($str)) return 0.0;
    return floatval($str);
}
function parse_percent_br($str) {
    return parse_money_br($str) / 100.0;
}
function fmt_brl($v) {
    return 'R$ ' . number_format((float)$v, 2, ',', '.');
}
function fmt_pct($v) {
    if (!is_finite($v)) return '—';
    return number_format($v * 100.0, 1, ',', '.') . '%';
}
function safe_str($v) { return htmlspecialchars((string)$v ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

// ---------- Read POST ----------
$action = $_POST['action'] ?? null;

// orçamento inputs
$renda_str = $_POST['renda'] ?? '';
$tipos     = isset($_POST['tipo']) && is_array($_POST['tipo']) ? $_POST['tipo'] : [];
$descs     = isset($_POST['desc']) && is_array($_POST['desc']) ? $_POST['desc'] : [];
$valores   = isset($_POST['valor']) && is_array($_POST['valor']) ? $_POST['valor'] : [];

// poupança inputs
$metaValor_str     = $_POST['metaValor'] ?? '';
$aporteMensal_str  = $_POST['aporteMensal'] ?? '';
$rendimentoMes_str = $_POST['rendimentoMes'] ?? '';

// empréstimo inputs
$loanValor_str    = $_POST['loanValor'] ?? '';
$loanJurosMes_str = $_POST['loanJurosMes'] ?? '';
$loanMeses        = isset($_POST['loanMeses']) ? intval($_POST['loanMeses']) : null;

// row management
$row_count = max(count($tipos), count($descs), count($valores));
if ($row_count === 0) {
    // linhas iniciais
    $tipos   = ['Fixa','Fixa','Fixa','Variável','Variável'];
    $descs   = ['Aluguel','Luz','Água','Mercado','Transporte'];
    $valores = ['','','','',''];
    $row_count = count($tipos);
}
if ($action === 'add_fixa') {
    $tipos[] = 'Fixa';     $descs[] = ''; $valores[] = '';
    $row_count++;
}
if ($action === 'add_variavel') {
    $tipos[] = 'Variável'; $descs[] = ''; $valores[] = '';
    $row_count++;
}
if ($action === 'remove_row' && isset($_POST['remove_index'])) {
    $idx = intval($_POST['remove_index']);
    if ($idx >= 0 && $idx < $row_count) {
        array_splice($tipos, $idx, 1);
        array_splice($descs, $idx, 1);
        array_splice($valores, $idx, 1);
        $row_count--;
    }
}

// ---------- Calculations ----------
// Orçamento
$renda = parse_money_br($renda_str);
$totalDespesas = 0.0;
for ($i=0; $i<$row_count; $i++) {
    $totalDespesas += parse_money_br($valores[$i] ?? '');
}
$saldo = $renda - $totalDespesas;
$dti = ($renda > 0) ? ($totalDespesas / $renda) : 0.0;
$taxaPoupanca = ($renda > 0) ? (max(0.0, $saldo) / $renda) : 0.0;
$reserva = $totalDespesas * 3.0; // 3 meses como ponto de partida
$saldoHint = ($saldo < 0) ? 'Atenção: saldo negativo.' : (($saldo == 0) ? 'Saldo zerado.' : 'Bom! Há sobra para poupança.');

// Poupança (tempo até a meta)
$poupancaResultado = '—';
$meta = parse_money_br($metaValor_str);
$aporte = parse_money_br($aporteMensal_str);
$i_mes = parse_percent_br($rendimentoMes_str);
if ($action === 'calc_poupanca') {
    if ($meta <= 0 || $aporte <= 0) {
        $poupancaResultado = 'Informe meta e aporte válidos.';
    } else {
        if ($i_mes == 0.0) {
            $meses = (int)ceil($meta / $aporte);
        } else {
            $rhs = 1.0 + $i_mes * ($meta / max($aporte, 1e-9));
            if ($rhs <= 0) {
                $poupancaResultado = 'Verifique os valores.';
            } else {
                $meses = (int)ceil(log($rhs) / log(1.0 + $i_mes));
            }
        }
        if (isset($meses)) {
            $anos = number_format($meses / 12.0, 2, ',', '.');
            $poupancaResultado = "{$meses} meses (~{$anos} anos) para alcançar a meta.";
        }
    }
}

// Empréstimo (Price)
$loanParcela = 0.0; $loanTotalPago = 0.0; $loanJurosTotais = 0.0;
$pv = parse_money_br($loanValor_str);
$i_loan = parse_percent_br($loanJurosMes_str);
$n = ($loanMeses !== null && $loanMeses > 0) ? $loanMeses : 0;
if ($action === 'calc_emprestimo') {
    if ($pv > 0 && $n > 0 && $i_loan >= 0) {
        if ($i_loan == 0.0) {
            $pmt = $pv / $n;
        } else {
            $pmt = $pv * ($i_loan * pow(1.0 + $i_loan, $n)) / (pow(1.0 + $i_loan, $n) - 1.0);
        }
        $loanParcela = $pmt;
        $loanTotalPago = $pmt * $n;
        $loanJurosTotais = $loanTotalPago - $pv;
    }
}

// Exportar CSV
if ($action === 'export_csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=orcamento.csv');
    $out = fopen('php://output', 'w');
    // BOM for Excel UTF-8
    fprintf($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Categoria','Descrição','Valor (R$)'], ';');
    for ($i=0; $i<$row_count; $i++) {
        $tipo = $tipos[$i] ?? '';
        $desc = $descs[$i] ?? '';
        $val  = parse_money_br($valores[$i] ?? '');
        fputcsv($out, [$tipo, $desc, number_format($val, 2, ',', '')], ';');
    }
    fputcsv($out, ['Renda','', number_format($renda, 2, ',', '')], ';');
    fputcsv($out, ['Despesas Totais','', number_format($totalDespesas, 2, ',', '')], ';');
    fputcsv($out, ['Saldo','', number_format($saldo, 2, ',', '')], ';');
    fclose($out);
    exit;
}
?>
<!doctype html>
<html lang="pt-br" data-bs-theme="light">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Finanças Residenciais (PHP)</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
  <style>
    body { padding-bottom: 3rem; }
    .currency::before { content: "R$ "; color: var(--bs-secondary); }
    .table input { min-width: 120px; }
    .badge-dot { height: .6rem; width: .6rem; display: inline-block; border-radius: 50%; margin-right: .35rem; }
  </style>
</head>
<body>
  <nav class="navbar navbar-expand-lg bg-body border-bottom sticky-top">
    <div class="container">
      <a class="navbar-brand fw-bold" href="#"><i class="bi bi-wallet2 me-2"></i>Finanças Residenciais</a>
      <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#nav">
        <span class="navbar-toggler-icon"></span>
      </button>
      <div id="nav" class="collapse navbar-collapse">
        <ul class="navbar-nav ms-auto">
          <li class="nav-item"><a class="nav-link" href="#orcamento">Orçamento</a></li>
          <li class="nav-item"><a class="nav-link" href="#poupanca">Poupança</a></li>
          <li class="nav-item"><a class="nav-link" href="#emprestimo">Empréstimo</a></li>
          <li class="nav-item"><a class="nav-link" href="#resumo">Resumo</a></li>
        </ul>
        <div class="ms-3 form-check form-switch">
          <input class="form-check-input" type="checkbox" id="themeToggle">
          <label class="form-check-label" for="themeToggle"><i class="bi bi-moon-stars"></i></label>
        </div>
      </div>
    </div>
  </nav>

  <main class="container mt-4">
    <div class="alert alert-info d-flex align-items-start" role="alert">
      <i class="bi bi-info-circle fs-4 me-2"></i>
      <div>
        Este é o app convertido para <strong>PHP (server-side)</strong>. Preencha os campos e use os botões para calcular.
        Todos os valores são considerados em BRL (R$).
      </div>
    </div>

    <!-- ORÇAMENTO -->
    <section id="orcamento" class="mb-5">
      <form method="post">
        <input type="hidden" name="action" value="calc_orcamento">
        <div class="row g-4">
          <div class="col-lg-5">
            <div class="card shadow-sm">
              <div class="card-header d-flex align-items-center">
                <span class="badge-dot bg-success"></span>
                <strong>Receitas</strong>
              </div>
              <div class="card-body">
                <div class="mb-3">
                  <label class="form-label">Renda mensal líquida (R$)</label>
                  <input type="text" inputmode="decimal" class="form-control" name="renda" placeholder="Ex.: 4500,00" value="<?php echo safe_str($renda_str); ?>">
                </div>
                <div class="mb-2 d-flex gap-2 flex-wrap">
                  <button class="btn btn-outline-primary" type="submit"><i class="bi bi-calculator"></i> Calcular orçamento</button>
                  <button class="btn btn-outline-secondary" type="submit" name="action" value="reset"><i class="bi bi-eraser"></i> Limpar</button>
                </div>
                <small class="text-secondary">Dica: use vírgula para centavos (ex.: 1.234,56).</small>
              </div>
            </div>
          </div>

          <div class="col-lg-7">
            <div class="card shadow-sm">
              <div class="card-header d-flex align-items-center justify-content-between">
                <div><span class="badge-dot bg-danger"></span><strong>Despesas</strong></div>
                <div class="btn-group">
                  <button class="btn btn-sm btn-outline-success" name="action" value="add_fixa"><i class="bi bi-plus-circle"></i> Fixa</button>
                  <button class="btn btn-sm btn-outline-warning" name="action" value="add_variavel"><i class="bi bi-plus-circle"></i> Variável</button>
                </div>
              </div>
              <div class="card-body">
                <div class="table-responsive">
                  <table class="table align-middle" id="tabelaDespesas">
                    <thead>
                      <tr>
                        <th style="width:25%">Tipo</th>
                        <th>Descrição</th>
                        <th style="width:25%">Valor (R$)</th>
                        <th style="width:1%"></th>
                      </tr>
                    </thead>
                    <tbody>
                      <?php for ($i=0; $i<$row_count; $i++): ?>
                      <tr>
                        <td>
                          <select class="form-select" name="tipo[]">
                            <?php $t = $tipos[$i] ?? 'Fixa'; ?>
                            <option <?php echo ($t==='Fixa'?'selected':''); ?>>Fixa</option>
                            <option <?php echo ($t==='Variável'?'selected':''); ?>>Variável</option>
                          </select>
                        </td>
                        <td><input type="text" class="form-control" name="desc[]" placeholder="Ex.: Aluguel / Mercado" value="<?php echo safe_str($descs[$i] ?? ''); ?>"></td>
                        <td><input type="text" class="form-control" name="valor[]" placeholder="0,00" value="<?php echo safe_str($valores[$i] ?? ''); ?>"></td>
                        <td class="text-end">
                          <button class="btn btn-sm btn-outline-danger" name="action" value="remove_row" formaction="" onclick="this.form.remove_index.value='<?php echo $i; ?>'"><i class="bi bi-trash"></i></button>
                        </td>
                      </tr>
                      <?php endfor; ?>
                    </tbody>
                    <tfoot>
                      <tr>
                        <th colspan="2" class="text-end">Total Despesas:</th>
                        <th><span id="totalDespesas" class="currency"><?php echo number_format($totalDespesas, 2, ',', '.'); ?></span></th>
                        <th></th>
                      </tr>
                    </tfoot>
                  </table>
                </div>

                <input type="hidden" name="remove_index" value="">

                <div class="row g-3">
                  <div class="col-md-4">
                    <div class="card border-0 bg-light">
                      <div class="card-body">
                        <div class="fw-semibold text-secondary">Saldo mensal</div>
                        <div id="saldo" class="fs-4"><?php echo fmt_brl($saldo); ?></div>
                        <small id="saldoHint" class="text-secondary"><?php echo safe_str($saldoHint); ?></small>
                      </div>
                    </div>
                  </div>
                  <div class="col-md-4">
                    <div class="card border-0 bg-light">
                      <div class="card-body">
                        <div class="fw-semibold text-secondary">Taxa de poupança</div>
                        <div id="taxaPoupanca" class="fs-5"><?php echo fmt_pct($taxaPoupanca); ?></div>
                        <small class="text-secondary">Meta sugerida: 10–20%</small>
                      </div>
                    </div>
                  </div>
                  <div class="col-md-4">
                    <div class="card border-0 bg-light">
                      <div class="card-body">
                        <div class="fw-semibold text-secondary">Reserva de emergência</div>
                        <div id="reserva" class="fs-6"><?php echo fmt_brl($reserva); ?></div>
                        <small class="text-secondary">Sugestão: 3–6 meses de despesas</small>
                      </div>
                    </div>
                  </div>
                </div>

              </div> <!-- card-body -->
            </div>
          </div>
        </div>
      </form>
    </section>

    <!-- POUPANÇA -->
    <section id="poupanca" class="mb-5">
      <form method="post" class="card shadow-sm">
        <div class="card-header d-flex align-items-center">
          <span class="badge-dot bg-primary"></span>
          <strong>Meta de Poupança</strong>
        </div>
        <div class="card-body">
          <div class="row g-3">
            <div class="col-md-3">
              <label class="form-label">Meta (R$)</label>
              <input type="text" class="form-control" name="metaValor" placeholder="Ex.: 10000,00" value="<?php echo safe_str($metaValor_str); ?>">
            </div>
            <div class="col-md-3">
              <label class="form-label">Aporte mensal (R$)</label>
              <input type="text" class="form-control" name="aporteMensal" placeholder="Ex.: 500,00" value="<?php echo safe_str($aporteMensal_str); ?>">
            </div>
            <div class="col-md-3">
              <label class="form-label">Rendimento ao mês (%)</label>
              <input type="text" class="form-control" name="rendimentoMes" placeholder="Ex.: 0,7" value="<?php echo safe_str($rendimentoMes_str); ?>">
            </div>
            <div class="col-md-3 d-grid">
              <label class="form-label invisible">.</label>
              <button class="btn btn-primary" type="submit" name="action" value="calc_poupanca"><i class="bi bi-hourglass-split"></i> Calcular tempo</button>
            </div>
          </div>
          <div class="mt-3">
            <div><strong>Resultado:</strong> <span id="poupancaResultado"><?php echo safe_str($poupancaResultado); ?></span></div>
            <small class="text-secondary">Fórmula: soma de série com juros compostos mensais.</small>
          </div>
        </div>
      </form>
    </section>

    <!-- EMPRÉSTIMO -->
    <section id="emprestimo" class="mb-5">
      <form method="post" class="card shadow-sm">
        <div class="card-header d-flex align-items-center">
          <span class="badge-dot bg-warning"></span>
          <strong>Simulador de Empréstimo (Tabela Price)</strong>
        </div>
        <div class="card-body">
          <div class="row g-3">
            <div class="col-md-3">
              <label class="form-label">Valor (R$)</label>
              <input type="text" class="form-control" name="loanValor" placeholder="Ex.: 20000,00" value="<?php echo safe_str($loanValor_str); ?>">
            </div>
            <div class="col-md-3">
              <label class="form-label">Taxa ao mês (%)</label>
              <input type="text" class="form-control" name="loanJurosMes" placeholder="Ex.: 2,0" value="<?php echo safe_str($loanJurosMes_str); ?>">
            </div>
            <div class="col-md-3">
              <label class="form-label">Prazo (meses)</label>
              <input type="number" class="form-control" name="loanMeses" placeholder="Ex.: 36" min="1" value="<?php echo ($loanMeses !== null && $loanMeses > 0) ? intval($loanMeses) : ''; ?>">
            </div>
            <div class="col-md-3 d-grid">
              <label class="form-label invisible">.</label>
              <button class="btn btn-warning" type="submit" name="action" value="calc_emprestimo"><i class="bi bi-cash-coin"></i> Calcular parcelas</button>
            </div>
          </div>

          <div class="row g-3 mt-3">
            <div class="col-md-4">
              <div class="card border-0 bg-light">
                <div class="card-body">
                  <div class="fw-semibold text-secondary">Parcela</div>
                  <div id="loanParcela" class="fs-4"><?php echo fmt_brl($loanParcela); ?></div>
                </div>
              </div>
            </div>
            <div class="col-md-4">
              <div class="card border-0 bg-light">
                <div class="card-body">
                  <div class="fw-semibold text-secondary">Total pago</div>
                  <div id="loanTotalPago" class="fs-5"><?php echo fmt_brl($loanTotalPago); ?></div>
                </div>
              </div>
            </div>
            <div class="col-md-4">
              <div class="card border-0 bg-light">
                <div class="card-body">
                  <div class="fw-semibold text-secondary">Juros totais</div>
                  <div id="loanJurosTotais" class="fs-6"><?php echo fmt_brl($loanJurosTotais); ?></div>
                </div>
              </div>
            </div>
          </div>

          <small class="text-secondary d-block mt-2">Observação: simulação educativa. Consulte custos adicionais (IOF, seguros, tarifas) com sua instituição.</small>
        </div>
      </form>
    </section>

    <!-- RESUMO -->
    <section id="resumo">
      <form method="post">
        <input type="hidden" name="action" value="export_csv">
        <div class="row g-4">
          <div class="col-lg-6">
            <div class="card shadow-sm">
              <div class="card-header"><strong>Resumo financeiro</strong></div>
              <div class="card-body">
                <ul class="list-group list-group-flush" id="listaResumo">
                  <li class="list-group-item d-flex justify-content-between">
                    <span>Renda mensal</span><span id="rendaResumo"><?php echo fmt_brl($renda); ?></span>
                  </li>
                  <li class="list-group-item d-flex justify-content-between">
                    <span>Total de despesas</span><span id="despesasResumo"><?php echo fmt_brl($totalDespesas); ?></span>
                  </li>
                  <li class="list-group-item d-flex justify-content-between">
                    <span>Saldo</span><span id="saldoResumo"><?php echo fmt_brl($saldo); ?></span>
                  </li>
                  <li class="list-group-item d-flex justify-content-between">
                    <span>DTI (Despesas / Renda)</span><span id="dtiResumo"><?php echo fmt_pct($dti); ?></span>
                  </li>
                </ul>
                <div class="mt-3 d-flex gap-2 flex-wrap">
                  <!-- Preserve data by embedding hidden inputs when exporting -->
                  <button class="btn btn-outline-secondary btn-sm" type="submit"><i class="bi bi-download"></i> Exportar .CSV</button>
                  <!-- Hidden fields to carry current state to CSV export -->
                  <input type="hidden" name="renda" value="<?php echo safe_str($renda_str); ?>">
                  <?php for ($i=0; $i<$row_count; $i++): ?>
                    <input type="hidden" name="tipo[]" value="<?php echo safe_str($tipos[$i] ?? ''); ?>">
                    <input type="hidden" name="desc[]" value="<?php echo safe_str($descs[$i] ?? ''); ?>">
                    <input type="hidden" name="valor[]" value="<?php echo safe_str($valores[$i] ?? ''); ?>">
                  <?php endfor; ?>
                </div>
              </div>
            </div>
          </div>
          <div class="col-lg-6">
            <div class="card shadow-sm">
              <div class="card-header"><strong>Dicas rápidas</strong></div>
              <div class="card-body">
                <ul class="mb-0">
                  <li>Mire guardar <strong>10–20% da renda</strong> todo mês.</li>
                  <li>Monte uma <strong>reserva de emergência</strong> de 3–6 meses das despesas.</li>
                  <li>Se o <strong>DTI</strong> passar de 50–60%, reavalie despesas e dívidas.</li>
                  <li>Revise assinaturas e gastos variáveis com frequência.</li>
                </ul>
              </div>
            </div>
          </div>
        </div>
      </form>
    </section>
  </main>

  <footer class="container mt-5 pt-3 border-top small text-secondary">
    Feito com Bootstrap. <span class="ms-2">© <span id="ano"></span></span>
  </footer>

  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
  <script>
    // Tema claro/escuro (frontend)
    const themeToggle = document.getElementById('themeToggle');
    const setTheme = (dark) => document.documentElement.setAttribute('data-bs-theme', dark ? 'dark' : 'light');
    themeToggle?.addEventListener('change', (e)=> setTheme(e.target.checked));
    document.getElementById('ano').textContent = new Date().getFullYear();

    // Ações de remover linha precisam setar o índice antes de enviar (já feito inline)
    // Nenhum cálculo é feito no JS — tudo no servidor.
  </script>
</body>
</html>
