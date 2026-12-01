<?php

namespace Tests\Feature;

use App\Enums\GrupoDre;
use App\Models\Conciliacao;
use App\Models\PoteConfiguracao;
use App\Models\User;
use App\Services\LeitorArquivoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CategoriaManualTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        // Palavras-chave salvas não devem mais influenciar a importação
        (new PoteConfiguracao())->forceFill(['chaves_lucro' => 'PIX JOAO', 'chaves_investimento' => 'INVESTIMENTOS'])->save();

        $csv = "Data,Lançamento,Razão Social,CNPJ,Valor\n"
            . "05/03/2026,PIX RECEBIDO,CLIENTE A,,\"10000,00\"\n"
            . "05/03/2026,TED RECEBIDA,CLIENTE B,,\"500,00\"\n"
            . "06/03/2026,PIX ENVIADO,JOAO SILVA,,\"-2000,00\"\n"
            . "07/03/2026,BOLETO,ALFA INVESTIMENTOS SA,,\"-800,00\"\n"
            . "09/03/2026,ALUGUEL LOJA,,,\"-3000,00\"\n";
        $f = tempnam(sys_get_temp_dir(), 'ext');
        file_put_contents($f, $csv);
        app(LeitorArquivoService::class)->processar($f, 'banco', 'itau', 3, 2026);
        unlink($f);
    }

    private function linha(string $trecho): Conciliacao
    {
        return Conciliacao::where('descricao', 'like', "%{$trecho}%")->firstOrFail();
    }

    private function mudarCategoria(Conciliacao $l, string $categoria)
    {
        return $this->actingAs($this->user)
            ->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class)
            ->patchJson(route('importacao.categoria', $l->id), ['categoria' => $categoria]);
    }

    public function test_importacao_usa_categorias_oficiais(): void
    {
        $this->assertSame('PIX', $this->linha('CLIENTE A')->categoria);
        $this->assertSame('Recebidos', $this->linha('CLIENTE B')->categoria);
        // Potes nunca são adivinhados: saídas entram como despesa padrão até o usuário reclassificar
        $this->assertSame('Outras Despesas', $this->linha('JOAO')->categoria);
        $this->assertSame('Outras Despesas', $this->linha('ALFA')->categoria);
        $this->assertFalse($this->linha('JOAO')->categoria_manual);
    }

    public function test_patch_muda_categoria_e_marca_manual(): void
    {
        $l = $this->linha('ALFA');
        $this->mudarCategoria($l, 'Despesas variáveis')->assertOk()->assertJson(['ok' => true, 'categoria' => 'Despesas variáveis']);

        $l->refresh();
        $this->assertSame('Despesas variáveis', $l->categoria);
        $this->assertTrue($l->categoria_manual);

        $this->mudarCategoria($this->linha('JOAO'), Conciliacao::POTE_LUCRO)->assertOk();
        $this->assertSame(Conciliacao::POTE_LUCRO, $this->linha('JOAO')->categoria);
    }

    public function test_patch_rejeita_categoria_de_outro_tipo_e_desconhecida(): void
    {
        $saida = $this->linha('ALUGUEL');
        $this->mudarCategoria($saida, 'PIX')->assertUnprocessable();
        $this->mudarCategoria($saida, 'Qualquer coisa')->assertUnprocessable();
        $this->mudarCategoria($this->linha('CLIENTE A'), Conciliacao::POTE_LUCRO)->assertUnprocessable();
        $this->assertSame('Outras Despesas', $saida->fresh()->categoria);
    }

    public function test_patch_exige_login_e_linha_bancaria(): void
    {
        $l = $this->linha('ALUGUEL');
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class)
            ->patchJson(route('importacao.categoria', $l->id), ['categoria' => 'Despesas fixas'])->assertUnauthorized();

        $maq = Conciliacao::create(['origem' => 'maquininha_vendas', 'conta_instituicao' => 'rede', 'mes_referencia' => 3, 'ano_referencia' => 2026,
            'data_transacao' => '2026-03-05', 'descricao' => 'VISA', 'tipo' => 'entrada', 'valor' => 10, 'categoria' => 'Recebidos']);
        $this->mudarCategoria($maq, 'PIX')->assertNotFound();
    }

    public function test_dre_respeita_categorias_manuais_e_legado(): void
    {
        $this->mudarCategoria($this->linha('ALFA'), 'Despesas variáveis')->assertOk();
        $this->mudarCategoria($this->linha('ALUGUEL'), 'Despesas fixas')->assertOk();
        $this->mudarCategoria($this->linha('JOAO'), Conciliacao::POTE_LUCRO)->assertOk();
        Conciliacao::create(['origem' => 'banco', 'conta_instituicao' => 'itau', 'mes_referencia' => 3, 'ano_referencia' => 2026,
            'data_transacao' => '2026-03-11', 'descricao' => 'LEGADO', 'tipo' => 'saida', 'valor' => 100, 'categoria' => 'Aporte Investimento']);

        $d = $this->actingAs($this->user)->get(route('dre.index', ['mes' => 3, 'ano' => 2026]))->assertOk()->viewData('receitaBruta');
        $this->assertEquals(10500, $d);

        $v = $this->get(route('dre.index', ['mes' => 3, 'ano' => 2026]));
        $this->assertEquals(800, $v->viewData('custosVariaveis'));
        $this->assertEquals(3000, $v->viewData('despesasFixas'));
        $this->assertEquals(6700, $v->viewData('resultadoOperacional'));
        $this->assertEquals(2000, $v->viewData('destLucro'));
        $this->assertEquals(100, $v->viewData('destInvestimento'));         // categoria legada
        $this->assertEquals(4600, $v->viewData('geracaoCaixa'));
        $this->assertSame(['Despesas variáveis' => 800.0], $v->viewData('detalhes')['custosVariaveis']);
        $this->assertSame(['Despesas fixas' => 3000.0], $v->viewData('detalhes')['despesasFixas']);
    }

    public function test_tela_de_detalhes_mostra_select_agrupado(): void
    {
        $html = $this->actingAs($this->user)
            ->get(route('importacao.index', ['ver_detalhes' => 1, 'origem' => 'banco', 'conta' => 'itau', 'mes' => 3, 'ano' => 2026]))
            ->assertOk()->getContent();

        $this->assertStringContainsString('categoriaLinha(', $html);
        // grupos do DRE como optgroup (na ordem da cascata)
        $this->assertMatchesRegularExpression('/<optgroup label="Dedução da receita">.*<optgroup label="Custo variável">.*<optgroup label="Despesa fixa">.*<optgroup label="Destinação \/ retirada">.*<optgroup label="Movimento neutro">/s', $html);
        $this->assertStringContainsString('<optgroup label="Receita operacional">', $html);
        $this->assertStringContainsString('<option value="Recebidos">', $html);
        $this->assertStringContainsString('<option value="Transferência entre contas">', $html);
        $this->assertStringContainsString('window.categoriaGrupos', $html);
        $this->assertStringContainsString('aria-describedby', $html);
    }

    public function test_toda_categoria_tem_grupo_e_aparece_no_tipo_certo(): void
    {
        foreach (Conciliacao::CATEGORIAS as $nome => [$grupo, $tipos]) {
            $this->assertInstanceOf(GrupoDre::class, $grupo, $nome);
            foreach ($tipos as $tipo) {
                $this->assertContains($nome, Conciliacao::opcoesPlanas($tipo), $nome);
                $this->assertSame($grupo, Conciliacao::grupoDe($nome, $tipo));
            }
        }
        // categorias essenciais
        $this->assertSame(GrupoDre::Neutro, Conciliacao::grupoDe('Transferência entre contas', 'saida'));
        $this->assertSame(GrupoDre::Destinacao, Conciliacao::grupoDe('Distribuição de lucro', 'saida'));
        $this->assertSame(GrupoDre::Destinacao, Conciliacao::grupoDe('Pró-labore', 'saida'));
        $this->assertSame(GrupoDre::Deducao, Conciliacao::grupoDe('Impostos', 'saida'));
        $this->assertSame(GrupoDre::ResultadoFinanceiro, Conciliacao::grupoDe('Rendimentos de aplicação', 'entrada'));
        // nome antigo continua no grupo certo; desconhecido cai no padrão do tipo
        $this->assertSame(GrupoDre::Destinacao, Conciliacao::grupoDe('Lucro distribuído aos sócios', 'saida'));
        $this->assertSame(GrupoDre::ReceitaOperacional, Conciliacao::grupoDe('Movimentação Bancária', 'entrada'));
        $this->assertSame(GrupoDre::DespesaFixa, Conciliacao::grupoDe(null, 'saida'));
        // as categorias da importação automática agora são escolhíveis (dá para voltar a elas)
        $this->assertContains('Impostos', Conciliacao::opcoesPlanas('saida'));
        $this->assertContains('Despesas Bancárias', Conciliacao::opcoesPlanas('saida'));
        $this->assertNotContains('PIX', Conciliacao::opcoesPlanas('saida'));
    }

    public function test_transferencia_fica_fora_do_dre_e_pro_labore_vira_destinacao(): void
    {
        // Março (fixture do setUp): +10.000 PIX, +500 TED, −2.000 João, −800 Alfa, −3.000 aluguel
        $this->mudarCategoria($this->linha('CLIENTE B'), 'Transferência entre contas')->assertOk(); // TED de conta própria
        $this->mudarCategoria($this->linha('ALFA'), 'Transferência entre contas')->assertOk();      // envio para conta própria
        $this->mudarCategoria($this->linha('JOAO'), 'Pró-labore')->assertOk();
        $this->assertSame('Transferência entre contas', $this->linha('CLIENTE B')->categoria);
        $this->assertTrue($this->linha('CLIENTE B')->categoria_manual);

        $v = $this->actingAs($this->user)->get(route('dre.index', ['mes' => 3, 'ano' => 2026]))->assertOk();
        $this->assertEquals(10000, $v->viewData('receitaBruta'));          // a TED própria não é receita
        $this->assertEquals(0, $v->viewData('custosVariaveis'));           // nem o envio é despesa
        $this->assertEquals(3000, $v->viewData('despesasFixas'));
        $this->assertEquals(7000, $v->viewData('resultadoOperacional'));   // pró-labore fora da operação
        $this->assertEquals(2000, $v->viewData('destProLabore'));
        $this->assertEquals(0, $v->viewData('destLucro'));                 // pró-labore tem linha própria
        $this->assertEquals(5000, $v->viewData('geracaoCaixa'));
        $this->assertEquals(1300, $v->viewData('transferenciasInternas'));
        $this->assertEquals(10500, $v->viewData('entradasItau'));          // o saldo do banco continua batendo com o extrato
        $this->assertEquals(5800, $v->viewData('saidasItau'));
    }

    public function test_nome_antigo_da_distribuicao_ainda_conta_como_destinacao(): void
    {
        $this->linha('JOAO')->forceFill(['categoria' => 'Lucro distribuído aos sócios', 'categoria_manual' => true])->save();

        $v = $this->actingAs($this->user)->get(route('dre.index', ['mes' => 3, 'ano' => 2026]))->assertOk();
        $this->assertEquals(2000, $v->viewData('destLucro'));

        $html = $this->get(route('importacao.index', ['ver_detalhes' => 1, 'origem' => 'banco', 'conta' => 'itau', 'mes' => 3, 'ano' => 2026]))->getContent();
        $this->assertStringContainsString('Lucro distribuído aos sócios (nome antigo)', $html);
    }
}
