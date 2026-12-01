<?php

namespace Tests\Feature;

use App\Models\Conciliacao;
use App\Models\User;
use App\Services\LeitorArquivoService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * Regressão: filtrar novembro não pode somar os primeiros dias de dezembro.
 * O extrato Bradesco de um mês traz, depois do "Total", a seção "Últimos Lançamentos"
 * com dias do mês seguinte (ex.: 30/11 e 01/12 no extrato de novembro).
 */
class CompetenciaMesTest extends TestCase
{
    use RefreshDatabase;

    /** Mesmo formato do extrato real (Bradesco, separado por vírgula, com as 3 seções). */
    private const EXTRATO_NOVEMBRO = ",,,,,\n"
        . ",Extrato de: Agência: 417  Conta: 189320-3,,,,\n"
        . "Data,Lançamento,Dcto.,Crédito (R$),Débito (R$),Saldo (R$)\n"
        . "30/10/2026,SALDO ANTERIOR,,,,\"58.096,91\"\n"
        . "03/11/2026,REDE MASTER CREDITO REDECARD S A,8355918,\"949,97\",,\"59.046,88\"\n"
        . "03/11/2026,PAGTO ELETRON  COBRANCA ENERGIA,380,,\"-2.273,52\",\"56.773,36\"\n"
        . "27/11/2026,REDE VISA DEBITO REDECARD S A,8355918,\"347,3\",,\"57.120,66\"\n"
        . "Total,,,\"1.297,27\",\"-2.273,52\",\"57.120,66\"\n"
        . ",,,,,\n"
        . ",Últimos Lançamentos,,,,\n"
        . ",,,,,\n"
        . "Data,Lançamento,Dcto.,Crédito (R$),Débito (R$),Saldo (R$)\n"
        . "27/11/2026,SALDO ANTERIOR,,,,\"57.120,66\"\n"
        . "30/11/2026,REDE MASTER CREDITO REDECARD S A,8355918,\"287,83\",,\"57.408,49\"\n"
        . "30/11/2026,PIX ENVIADO DES: Karoline dos Santos D 30/11,1849096,,-500,\"56.908,49\"\n"
        . "01/12/2026,REDE MASTER CREDITO REDECARD S A,237201,\"146,98\",,\"57.055,47\"\n"
        . "01/12/2026,REDE VISA CREDITO REDECARD S A,237201,\"358,56\",,\"57.414,03\"\n"
        . "01/12/2026,REDE ELO CREDITO REDECARD S A,237201,\"154,82\",,\"57.568,85\"\n"
        . "Total,,,\"948,19\",-500,\"57.568,85\"\n"
        . ",,,,,\n"
        . ",Saldos Invest Fácil / Plus,,,,\n"
        . ",,,,,\n"
        . "Data,Histórico,Valor (R$),,,\n"
        . "03/11/2026,SALDO INVEST FÁCIL,\"40.772,76\",,,\n"
        . "30/11/2026,SALDO INVEST FÁCIL,\"42.353,92\",,,\n";

    private function importar(string $csv, int $mes = 11, int $ano = 2026): LeitorArquivoService
    {
        $f = tempnam(sys_get_temp_dir(), 'ext');
        file_put_contents($f, $csv);
        $leitor = app(LeitorArquivoService::class);
        $leitor->processar($f, 'banco', 'bradesco', $mes, $ano);
        unlink($f);

        return $leitor;
    }

    public function test_limites_exatos_do_mes(): void
    {
        $this->assertSame(['2026-11-01', '2026-11-30 23:59:59'], Conciliacao::limitesDoMes(11, 2026));
        $this->assertSame(['2026-12-01', '2026-12-31 23:59:59'], Conciliacao::limitesDoMes(12, 2026));
        $this->assertSame(['2028-02-01', '2028-02-29 23:59:59'], Conciliacao::limitesDoMes(2, 2028)); // bissexto
        $this->assertSame(['2026-01-31' < '2026-02-01', '2026-11-30' <= '2026-11-30 23:59:59', '2026-12-01' <= '2026-11-30 23:59:59'], [true, true, false]);
    }

    public function test_importacao_de_novembro_ignora_os_dias_de_dezembro_do_extrato(): void
    {
        $leitor = $this->importar(self::EXTRATO_NOVEMBRO);

        // 3 do bloco principal + 2 de 30/11 da seção "Últimos Lançamentos"; saldos e totais não entram
        $this->assertSame(5, Conciliacao::count());
        $this->assertSame(0, Conciliacao::where('data_transacao', '>=', '2026-12-01')->count());
        $this->assertSame(2, Conciliacao::where('data_transacao', '2026-11-30')->count());
        $this->assertSame(['01/12/2026', '01/12/2026', '01/12/2026'], $leitor->foraDoMes);

        $this->assertEqualsWithDelta(949.97 + 347.3 + 287.83, Conciliacao::where('tipo', 'entrada')->sum('valor'), 0.001);
        $this->assertEqualsWithDelta(2273.52 + 500, Conciliacao::where('tipo', 'saida')->sum('valor'), 0.001);
    }

    public function test_dashboard_e_dre_nao_somam_dezembro_mesmo_com_dados_antigos(): void
    {
        Carbon::setTestNow('2026-11-30 22:00');
        $this->actingAs(User::factory()->create());

        $linha = fn (string $data, float $valor, int $mes = 11) => Conciliacao::create([
            'origem' => 'banco', 'conta_instituicao' => 'bradesco', 'mes_referencia' => $mes, 'ano_referencia' => 2026,
            'data_transacao' => $data, 'descricao' => 'REDE', 'tipo' => 'entrada', 'valor' => $valor, 'categoria' => 'Recebidos',
        ]);
        $linha('2026-11-01', 100);           // 1º dia: entra
        $linha('2026-11-30', 200);           // último dia: entra
        $linha('2026-12-01', 660.36);        // gravado no lote de novembro por importação antiga: NÃO entra
        $linha('2026-12-01', 50, 12);        // lote de dezembro: não é novembro

        $this->assertEquals(300, $this->get(route('dashboard'))->assertOk()->viewData('receitasMes'));

        $dre = $this->get(route('dre.index', ['mes' => 11, 'ano' => 2026]))->assertOk();
        $this->assertEquals(300, $dre->viewData('entradasBradesco'));

        $dez = $this->get(route('dre.index', ['mes' => 12, 'ano' => 2026]))->assertOk();
        $this->assertEquals(50, $dez->viewData('entradasBradesco')); // o 01/12 conta uma vez só, no lote certo
    }

    public function test_aviso_na_tela_de_importacao(): void
    {
        $this->actingAs(User::factory()->create());

        $arquivo = UploadedFile::fake()->createWithContent('Extrato Bradesco 01.11.csv', self::EXTRATO_NOVEMBRO);
        $this->post(route('importacao.upload'), [
            'mes' => 11, 'ano' => 2026, 'tipo_arquivo' => 'banco', 'conta_banco' => 'bradesco', 'arquivo_importacao' => $arquivo,
        ])->assertRedirect()->assertSessionHas('status', fn ($s) => str_contains($s, '5 linhas importadas')
            && str_contains($s, '3 linhas ignoradas por ser de outro mês (01/12/2026)'));
    }
}
