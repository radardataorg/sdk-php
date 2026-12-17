<?php

namespace RadarData\Testes;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use RadarData\Configuracao;
use RadarData\Erros\Conflito;
use RadarData\Erros\EntradaInvalida;
use RadarData\Erros\ErroDoServidor;
use RadarData\Erros\FalhaDeRede;
use RadarData\Erros\NaoEncontrado;
use RadarData\Erros\SaldoInsuficiente;
use RadarData\RadarData;
use RadarData\Recursos\Mensagens;

/** Mensagens e resultado de consulta (D-0130): o SMS repete com a mesma chave, porque a api devolve a primeira. */
class MensagensTest extends TestCase
{
    /** @var list<array{request: Request}> */
    private array $enviados = [];

    private const ACEITA = ['id' => 'k3x9q2m7v1w8z4t6r0p5n2bc', 'canal' => 'sms', 'para' => '(11) *****-9999', 'status' => 'aceita', 'erro' => null, 'preco' => 10, 'preco_milesimos' => 99];

    private function radar(array $respostas): RadarData
    {
        $this->enviados = [];
        $pilha = HandlerStack::create(new MockHandler($respostas));
        $pilha->push(Middleware::history($this->enviados));

        return new RadarData(new Configuracao(
            token: 'tok',
            http: new Client(['handler' => $pilha, 'base_uri' => 'https://api.exemplo/api/v2/', 'http_errors' => false]),
        ));
    }

    public function test_envia_sms_com_a_chave_e_devolve_mensagem_e_saldo(): void
    {
        $r = $this->radar([new Response(201, [], json_encode(['data' => self::ACEITA, 'meta' => ['saldo' => 9990, 'preco' => 10, 'preco_milesimos' => 99, 'sandbox' => false]]))])
            ->mensagens()->enviar('+5511999999999', 'Seu codigo e 482913.', 'pedido-1-codigo');

        $req = $this->enviados[0]['request'];
        $this->assertSame('POST', $req->getMethod());
        $this->assertSame('/api/v2/mensagens', $req->getUri()->getPath());
        $this->assertSame('pedido-1-codigo', $req->getHeaderLine('Idempotency-Key'));
        $this->assertSame(['canal' => 'sms', 'para' => '+5511999999999', 'texto' => 'Seu codigo e 482913.'], json_decode((string) $req->getBody(), true));
        $this->assertSame('aceita', $r['mensagem']['status']);
        $this->assertSame(9990, $r['meta']['saldo']);
        $this->assertSame(10, $r['meta']['preco']);
        $this->assertSame(99, $r['meta']['preco_milesimos']);
        $this->assertSame(99, $r['mensagem']['preco_milesimos']);
    }

    public function test_sem_chave_gera_uma_e_repete_com_a_mesma_depois_de_503(): void
    {
        $radar = $this->radar([
            new Response(503, [], json_encode(['error' => ['code' => 'fornecedor_offline', 'message' => 'fora']])),
            new Response(201, [], json_encode(['data' => self::ACEITA, 'meta' => []])),
        ]);

        $radar->mensagens()->enviar('11999999999', 'oi');

        $this->assertCount(2, $this->enviados);
        $chave = $this->enviados[0]['request']->getHeaderLine('Idempotency-Key');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $chave);
        $this->assertSame($chave, $this->enviados[1]['request']->getHeaderLine('Idempotency-Key'));
    }

    public function test_emoji_vira_entrada_invalida_com_o_codigo_da_api(): void
    {
        $radar = $this->radar([new Response(422, [], json_encode(['error' => ['code' => 'texto_invalido', 'message' => 'x']]))]);

        try {
            $radar->mensagens()->enviar('11999999999', "oi \u{1F600}");
            $this->fail('deveria lancar');
        } catch (EntradaInvalida $e) {
            $this->assertSame('texto_invalido', $e->codigo);
        }
        $this->assertCount(1, $this->enviados);
    }

    public function test_lista_paginada_e_mostra_uma(): void
    {
        $radar = $this->radar([
            new Response(200, [], json_encode(['data' => [self::ACEITA], 'meta' => ['pagina' => 2, 'paginas' => 3, 'total' => 51]])),
            new Response(200, [], json_encode(['data' => self::ACEITA + ['texto' => 'oi']])),
        ]);

        $pagina = $radar->mensagens()->listar(2, 25);
        $uma = $radar->mensagens()->obter(self::ACEITA['id']);

        $this->assertSame('page=2&per_page=25', $this->enviados[0]['request']->getUri()->getQuery());
        $this->assertSame(51, $pagina['meta']['total']);
        $this->assertSame('/api/v2/mensagens/'.self::ACEITA['id'], $this->enviados[1]['request']->getUri()->getPath());
        $this->assertSame('oi', $uma['texto']);
    }

    /** D-0133: nao entregue tem status proprio e continua cobrada; falhou e o devolvido. */
    public function test_sms_nao_entregue_tem_status_proprio_sem_erro(): void
    {
        $radar = $this->radar([new Response(200, [], json_encode(['data' => ['status' => 'nao_entregue', 'erro' => null, 'entregue_em' => null] + self::ACEITA]))]);

        $uma = $radar->mensagens()->obter(self::ACEITA['id']);

        $this->assertSame(Mensagens::STATUS_NAO_ENTREGUE, $uma['status']);
        $this->assertNull($uma['erro']);
        $this->assertSame(10, $uma['preco']);
        $this->assertSame(99, $uma['preco_milesimos']);
    }

    public function test_resultado_de_consulta_devolve_o_corpo_inteiro(): void
    {
        $r = $this->radar([new Response(200, [], json_encode(['data' => null, 'meta' => ['consulta_id' => 'abc', 'status' => 'em_andamento']]))])
            ->consultas()->resultado('abc');

        $this->assertSame('/api/v2/consultas/abc', $this->enviados[0]['request']->getUri()->getPath());
        $this->assertSame('em_andamento', $r['meta']['status']);
    }

    public function test_resposta_perdida_e_409_vira_conflito_com_a_chave_no_erro(): void
    {
        $radar = $this->radar([
            new ConnectException('caiu', new Request('POST', 'mensagens')),
            new Response(409, [], json_encode(['error' => ['code' => 'idempotency_em_processamento', 'message' => 'x']])),
        ]);

        try {
            $radar->mensagens()->enviar('11999999999', 'oi');
            $this->fail('deveria lancar');
        } catch (Conflito $e) {
            $this->assertSame('idempotency_em_processamento', $e->codigo);
            $this->assertSame($this->enviados[0]['request']->getHeaderLine('Idempotency-Key'), $e->chaveIdempotencia);
        }
    }

    public function test_falha_de_rede_em_todas_as_tentativas_leva_a_chave(): void
    {
        $falha = fn () => new ConnectException('caiu', new Request('POST', 'mensagens'));
        $radar = $this->radar([$falha(), $falha(), $falha()]);

        try {
            $radar->mensagens()->enviar('11999999999', 'oi', 'minha');
            $this->fail('deveria lancar');
        } catch (FalhaDeRede $e) {
            $this->assertSame('minha', $e->chaveIdempotencia);
        }
    }

    public function test_chave_vazia_gera_uma(): void
    {
        $this->radar([new Response(201, [], json_encode(['data' => self::ACEITA, 'meta' => []]))])->mensagens()->enviar('11999999999', 'oi', '');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $this->enviados[0]['request']->getHeaderLine('Idempotency-Key'));
    }

    public function test_envio_incerto_nao_e_repetido(): void
    {
        $radar = $this->radar([
            new Response(504, [], json_encode(['error' => ['code' => 'envio_incerto', 'message' => 'x']])),
            new Response(201, [], json_encode(['data' => self::ACEITA, 'meta' => []])),
        ]);

        try {
            $radar->mensagens()->enviar('11999999999', 'oi');
            $this->fail('deveria lancar');
        } catch (ErroDoServidor $e) {
            $this->assertSame('envio_incerto', $e->codigo);
        }
        $this->assertCount(1, $this->enviados);
    }

    public function test_evento_assinado_sobre_o_corpo_exato(): void
    {
        $this->radar([new Response(202, [], json_encode(['data' => ['repetido' => false, 'analises' => []], 'avisos' => []]))])
            ->eventos()->enviar('pedido.criado', 'pedido-9', ['valor' => 100], 's3gr3do');

        $req = $this->enviados[0]['request'];
        $corpo = (string) $req->getBody();
        $this->assertSame('/api/v2/eventos', $req->getUri()->getPath());
        $this->assertSame(['evento' => 'pedido.criado', 'chave' => 'pedido-9', 'dados' => ['valor' => 100]], json_decode($corpo, true));
        $this->assertSame('sha256='.hash_hmac('sha256', $corpo, 's3gr3do'), $req->getHeaderLine('X-RadarData-Signature'));
        $this->assertSame('Bearer tok', $req->getHeaderLine('Authorization'));
        $this->assertSame('application/json', $req->getHeaderLine('Content-Type'));
    }

    public function test_evento_sem_dados_manda_objeto_e_sem_segredo_vai_sem_assinatura(): void
    {
        $this->radar([new Response(202, [], json_encode(['data' => []]))])->eventos()->enviar('pedido.criado', 'pedido-9');

        $req = $this->enviados[0]['request'];
        $this->assertStringContainsString('"dados":{}', (string) $req->getBody());
        $this->assertFalse($req->hasHeader('X-RadarData-Signature'));
    }

    public function test_operacoes_registra_lista_mostra_e_decide(): void
    {
        $ok = fn () => new Response(200, [], json_encode(['data' => ['id' => 'o1']]));
        $radar = $this->radar([$ok(), $ok(), $ok(), $ok()]);

        $radar->operacoes()->registrar(['cliente_documento' => '11222333000181', 'sacado_documento' => '52998224725', 'valor' => 150000], 'op-1');
        $radar->operacoes()->listar(2, 25, true, '2026-11-01');
        $radar->operacoes()->mostrar('o1');
        $radar->operacoes()->decidir('o1', 'ARQUIVAR', 'Operacao conferida com o cliente.');

        $this->assertSame('op-1', $this->enviados[0]['request']->getHeaderLine('Idempotency-Key'));
        $this->assertSame('page=2&per_page=25&revisar=1&de=2026-11-01', $this->enviados[1]['request']->getUri()->getQuery());
        $this->assertSame('/api/v2/operacoes/o1', $this->enviados[2]['request']->getUri()->getPath());
        $this->assertSame(['decisao' => 'ARQUIVAR', 'motivo' => 'Operacao conferida com o cliente.'], json_decode((string) $this->enviados[3]['request']->getBody(), true));
    }

    public function test_whatsapp_com_modelo_numero_de_saida_e_lista_de_modelos(): void
    {
        $radar = $this->radar([
            new Response(201, [], json_encode(['data' => self::ACEITA, 'meta' => ['preco' => 30]])),
            new Response(200, [], json_encode(['data' => [['nome' => 'pedido_enviado', 'status' => 'aprovado', 'parametros' => 2]]])),
        ]);

        $radar->mensagens()->enviar('+5519984250269', null, 'pedido-1', 'whatsapp', str_repeat('n', 24), ['nome' => 'pedido_enviado', 'parametros' => ['Maria', '48213']]);
        $modelos = $radar->mensagens()->modelos(str_repeat('n', 24));

        $this->assertSame(['canal' => 'whatsapp', 'para' => '+5519984250269', 'modelo' => ['nome' => 'pedido_enviado', 'parametros' => ['Maria', '48213'], 'idioma' => 'pt_BR'], 'de' => str_repeat('n', 24)], json_decode((string) $this->enviados[0]['request']->getBody(), true));
        $this->assertSame('de='.str_repeat('n', 24), $this->enviados[1]['request']->getUri()->getQuery());
        $this->assertSame('pedido_enviado', $modelos[0]['nome']);
        $this->assertSame(Mensagens::MODELO_APROVADO, $modelos[0]['status']);
    }

    public function test_messenger_responde_a_recebida_com_de_e_conexao(): void
    {
        $pagina = str_repeat('p', 24);
        $recebida = ['id' => str_repeat('m', 24), 'canal' => 'messenger', 'direcao' => 'entrada', 'conexao' => $pagina, 'de' => '24718302957461803', 'nome' => null, 'texto' => 'oi'];
        $r = $this->radar([new Response(201, [], json_encode(['data' => ['canal' => 'messenger', 'para' => '***1803', 'conexao' => $pagina, 'preco' => 0] + self::ACEITA, 'meta' => ['preco' => 0]]))])
            ->mensagens()->enviar($recebida['de'], 'Ola, como posso ajudar?', canal: Mensagens::CANAL_MESSENGER, de: $recebida['conexao']);

        $this->assertSame(['canal' => 'messenger', 'para' => '24718302957461803', 'texto' => 'Ola, como posso ajudar?', 'de' => $pagina], json_decode((string) $this->enviados[0]['request']->getBody(), true));
        $this->assertSame($pagina, $r['mensagem']['conexao']);
        $this->assertSame(0, $r['meta']['preco']);
    }

    public function test_instagram_com_etiqueta_de_atendimento_humano(): void
    {
        $this->radar([new Response(201, [], json_encode(['data' => self::ACEITA, 'meta' => []]))])
            ->mensagens()->enviar('24718302957461803', 'Seguimos com o seu caso.', canal: 'instagram', etiqueta: Mensagens::ETIQUETA_ATENDIMENTO_HUMANO);

        $this->assertSame(['canal' => 'instagram', 'para' => '24718302957461803', 'texto' => 'Seguimos com o seu caso.', 'etiqueta' => 'atendimento_humano'], json_decode((string) $this->enviados[0]['request']->getBody(), true));
    }

    public function test_mensalidade_em_aberto_vira_saldo_insuficiente_sem_repetir(): void
    {
        $radar = $this->radar([new Response(402, [], json_encode(['error' => ['code' => 'mensalidade_em_aberto', 'message' => 'x']]))]);

        try {
            $radar->mensagens()->enviar('24718302957461803', 'oi', canal: 'messenger');
            $this->fail('deveria lancar');
        } catch (SaldoInsuficiente $e) {
            $this->assertSame('mensalidade_em_aberto', $e->codigo);
        }
        $this->assertCount(1, $this->enviados);
    }

    private const MODELO = [
        'id' => 'aaaaaaaaaaaaaaaaaaaaaaaa', 'nome' => 'pedido_enviado', 'idioma' => 'pt_BR', 'categoria' => 'utilidade',
        'status' => 'pendente', 'motivo_rejeicao' => null, 'qualidade' => null, 'cabecalho' => null,
        'corpo' => ['texto' => 'Oi {{1}}, seu pedido saiu.', 'exemplos' => ['Maria']], 'rodape' => null,
        'botoes' => [], 'autenticacao' => null, 'parametros' => 1, 'texto' => 'Oi {{1}}, seu pedido saiu.',
    ];

    public function test_whatsapp_modelo_com_cabecalho_de_imagem_e_botao_de_url(): void
    {
        $r = $this->radar([new Response(201, [], json_encode(['data' => self::ACEITA + ['janela' => null, 'modelo_categoria' => 'utilidade'], 'meta' => ['preco' => 3]]))])
            ->mensagens()->enviar('+5511999999999', null, 'pedido-1', 'whatsapp', modelo: [
                'nome' => 'pedido_enviado',
                'parametros' => ['Maria'],
                'cabecalho' => ['link' => 'https://loja.exemplo/caixa.jpg', 'tipo' => 'imagem'],
                'botoes' => [['indice' => 0, 'valor' => '48213']],
            ]);

        $corpo = json_decode((string) $this->enviados[0]['request']->getBody(), true);
        $this->assertSame(['link' => 'https://loja.exemplo/caixa.jpg', 'tipo' => 'imagem'], $corpo['modelo']['cabecalho']);
        $this->assertSame([['indice' => 0, 'valor' => '48213']], $corpo['modelo']['botoes']);
        $this->assertSame('pt_BR', $corpo['modelo']['idioma']);
        $this->assertNull($r['mensagem']['janela']);
        $this->assertSame('utilidade', $r['mensagem']['modelo_categoria']);
    }

    public function test_cria_modelo_com_idioma_padrao_e_numero_sem_chave(): void
    {
        $de = str_repeat('n', 24);
        $m = $this->radar([new Response(201, [], json_encode(['data' => self::MODELO]))])
            ->mensagens()->criarModelo([
                'nome' => 'pedido_enviado',
                'categoria' => Mensagens::CATEGORIA_UTILIDADE,
                'corpo' => ['texto' => 'Oi {{1}}, seu pedido saiu.', 'exemplos' => ['Maria']],
                'botoes' => [['tipo' => 'url', 'texto' => 'Rastrear', 'url' => 'https://loja.exemplo/r/{{1}}', 'exemplo' => '48213']],
            ], $de);

        $req = $this->enviados[0]['request'];
        $this->assertSame('POST', $req->getMethod());
        $this->assertSame('/api/v2/mensagens/modelos', $req->getUri()->getPath());
        $this->assertSame('', $req->getHeaderLine('Idempotency-Key'));
        $corpo = json_decode((string) $req->getBody(), true);
        $this->assertSame('pt_BR', $corpo['idioma']);
        $this->assertSame($de, $corpo['de']);
        $this->assertSame('utilidade', $corpo['categoria']);
        $this->assertSame(Mensagens::MODELO_PENDENTE, $m['status']);
    }

    public function test_modelo_invalido_traz_os_campos_e_nao_repete(): void
    {
        $campos = ['corpo.texto' => 'O texto nao pode comecar nem terminar com uma variavel.'];
        $radar = $this->radar([new Response(422, [], json_encode(['error' => ['code' => 'modelo_invalido', 'message' => 'x', 'campos' => $campos]]))]);

        try {
            $radar->mensagens()->criarModelo(['nome' => 'x', 'categoria' => 'marketing', 'corpo' => ['texto' => '{{1}}']]);
            $this->fail('deveria lancar');
        } catch (EntradaInvalida $e) {
            $this->assertSame('modelo_invalido', $e->codigo);
            $this->assertSame($campos, $e->corpo['error']['campos']);
        }
        $this->assertCount(1, $this->enviados);
    }

    public function test_mostra_edita_e_exclui_pelo_id(): void
    {
        $id = self::MODELO['id'];
        $de = str_repeat('n', 24);
        $radar = $this->radar([
            new Response(200, [], json_encode(['data' => self::MODELO])),
            new Response(200, [], json_encode(['data' => self::MODELO])),
            new Response(200, [], json_encode(['data' => ['id' => $id, 'nome' => 'pedido_enviado', 'idioma' => 'pt_BR', 'status' => 'excluido']])),
        ]);

        $radar->mensagens()->modelo($id, $de);
        $radar->mensagens()->editarModelo($id, ['corpo' => ['texto' => 'Ola {{1}}, seu pedido saiu.', 'exemplos' => ['Maria']]], $de);
        $excluido = $radar->mensagens()->excluirModelo($id);

        $this->assertSame('GET', $this->enviados[0]['request']->getMethod());
        $this->assertSame('/api/v2/mensagens/modelos/'.$id, $this->enviados[0]['request']->getUri()->getPath());
        $this->assertSame('de='.$de, $this->enviados[0]['request']->getUri()->getQuery());
        $this->assertSame('PUT', $this->enviados[1]['request']->getMethod());
        $this->assertSame(['corpo' => ['texto' => 'Ola {{1}}, seu pedido saiu.', 'exemplos' => ['Maria']], 'de' => $de], json_decode((string) $this->enviados[1]['request']->getBody(), true));
        $this->assertSame('DELETE', $this->enviados[2]['request']->getMethod());
        $this->assertSame('', $this->enviados[2]['request']->getUri()->getQuery());
        $this->assertSame('excluido', $excluido['status']);
    }

    private const NUMERO = [
        'id' => 'nnnnnnnnnnnnnnnnnnnnnnnn',
        'canal' => 'whatsapp',
        'numero' => '+55 (19) *****-0269',
        'nome' => 'Loja Exemplo',
        'status' => 'ativo',
        'principal' => true,
        'qualidade' => 'alta',
        'limite' => ['nivel' => '2k', 'contatos_24h' => 2000],
        'vazao' => 'padrao',
        'nome_status' => 'pendente',
        'situacao_conta' => 'disponivel',
        'atualizado_em' => '2026-12-03T10:00:00-03:00',
    ];

    public function test_lista_os_numeros_com_qualidade_e_limite_traduzidos(): void
    {
        $semNota = ['id' => str_repeat('m', 24), 'principal' => false, 'qualidade' => null, 'limite' => null, 'vazao' => null, 'nome_status' => null, 'situacao_conta' => null] + self::NUMERO;
        $radar = $this->radar([new Response(200, [], json_encode(['data' => [self::NUMERO, $semNota]]))]);

        $numeros = $radar->mensagens()->numeros();

        $this->assertSame('GET', $this->enviados[0]['request']->getMethod());
        $this->assertSame('https://api.exemplo/api/v2/mensagens/numeros', (string) $this->enviados[0]['request']->getUri());
        $this->assertCount(2, $numeros);
        $this->assertSame(Mensagens::QUALIDADE_ALTA, $numeros[0]['qualidade']);
        $this->assertSame(['nivel' => '2k', 'contatos_24h' => 2000], $numeros[0]['limite']);
        $this->assertNull($numeros[1]['limite']);
        $this->assertNull($numeros[1]['qualidade']);
    }

    public function test_lista_de_numeros_vazia(): void
    {
        $radar = $this->radar([new Response(200, [], json_encode(['data' => []]))]);
        $this->assertSame([], $radar->mensagens()->numeros());
    }

    public function test_mostra_um_numero_com_o_id_escapado(): void
    {
        $radar = $this->radar([new Response(200, [], json_encode(['data' => ['limite' => ['nivel' => 'ilimitado', 'contatos_24h' => null]] + self::NUMERO]))]);

        $numero = $radar->mensagens()->numero('abc/../x');

        $this->assertSame('/api/v2/mensagens/numeros/abc%2F..%2Fx', $this->enviados[0]['request']->getUri()->getPath());
        $this->assertSame(['nivel' => 'ilimitado', 'contatos_24h' => null], $numero['limite']);
    }

    public function test_numero_de_outra_conta_vira_nao_encontrado_sem_repetir(): void
    {
        $radar = $this->radar([new Response(404, [], json_encode(['error' => ['code' => 'nao_encontrado', 'message' => 'x']]))]);

        try {
            $radar->mensagens()->numero(str_repeat('x', 24));
            $this->fail('deveria lancar');
        } catch (NaoEncontrado $e) {
            $this->assertSame('nao_encontrado', $e->codigo);
        }
        $this->assertCount(1, $this->enviados);
    }

    public function test_modelo_nao_editavel_e_nao_encontrado(): void
    {
        $radar = $this->radar([
            new Response(409, [], json_encode(['error' => ['code' => 'modelo_nao_editavel', 'message' => 'x']])),
            new Response(404, [], json_encode(['error' => ['code' => 'modelo_nao_encontrado', 'message' => 'x']])),
        ]);

        try {
            $radar->mensagens()->editarModelo(self::MODELO['id'], ['categoria' => 'marketing']);
            $this->fail('deveria lancar');
        } catch (Conflito $e) {
            $this->assertSame('modelo_nao_editavel', $e->codigo);
        }
        try {
            $radar->mensagens()->modelo(self::MODELO['id']);
            $this->fail('deveria lancar');
        } catch (NaoEncontrado $e) {
            $this->assertSame('modelo_nao_encontrado', $e->codigo);
        }
    }

    public function test_sobe_arquivo_do_cabecalho_por_multipart(): void
    {
        $de = str_repeat('n', 24);
        $arquivo = fopen('php://memory', 'r+');
        fwrite($arquivo, "\xff\xd8\xff");
        rewind($arquivo);

        $r = $this->radar([new Response(201, [], json_encode(['data' => ['arquivo_id' => '4::aGFuZGxl', 'tipo' => 'imagem']]))])
            ->mensagens()->subirArquivoDeModelo($arquivo, 'caixa.jpg', $de);

        $req = $this->enviados[0]['request'];
        $this->assertSame('/api/v2/mensagens/modelos/arquivo', $req->getUri()->getPath());
        $this->assertSame('de='.$de, $req->getUri()->getQuery());
        $this->assertStringStartsWith('multipart/form-data; boundary=', $req->getHeaderLine('Content-Type'));
        $this->assertStringContainsString('filename="caixa.jpg"', (string) $req->getBody());
        $this->assertSame(['arquivo_id' => '4::aGFuZGxl', 'tipo' => 'imagem'], $r);
    }

    public function test_lote_manda_a_lista_com_a_chave_e_devolve_o_lote(): void
    {
        $lote = ['id' => 'a1b2c3d4e5f6g7h8i9j0k1l2', 'canal' => 'sms', 'status' => 'processando', 'total' => 2, 'contagem' => ['pendente' => 2]];
        $r = $this->radar([new Response(202, [], json_encode(['data' => $lote]))])
            ->mensagens()->enviarLote(['+5511999999999', '+5521988887777'], 'Sua fatura vence amanha', 'campanha-12', ritmo: ['por_minuto' => 5]);

        $req = $this->enviados[0]['request'];
        $this->assertSame('POST', $req->getMethod());
        $this->assertSame('/api/v2/mensagens/lotes', $req->getUri()->getPath());
        $this->assertSame('campanha-12', $req->getHeaderLine('Idempotency-Key'));
        $this->assertSame(['canal' => 'sms', 'destinatarios' => ['+5511999999999', '+5521988887777'], 'texto' => 'Sua fatura vence amanha', 'ritmo' => ['por_minuto' => 5]], json_decode((string) $req->getBody(), true));
        $this->assertSame('processando', $r['status']);
    }

    public function test_lote_de_whatsapp_com_parametros_por_numero_e_chave_gerada(): void
    {
        $this->radar([new Response(202, [], json_encode(['data' => ['id' => 'x', 'status' => 'processando']]))])
            ->mensagens()->enviarLote([['para' => '+5511999999999', 'parametros' => ['Ana']]], canal: Mensagens::CANAL_WHATSAPP, modelo: ['nome' => 'aviso_fatura']);

        $req = $this->enviados[0]['request'];
        $this->assertNotSame('', $req->getHeaderLine('Idempotency-Key'));
        $this->assertSame([
            'canal' => 'whatsapp',
            'destinatarios' => [['para' => '+5511999999999', 'parametros' => ['Ana']]],
            'modelo' => ['nome' => 'aviso_fatura', 'idioma' => 'pt_BR', 'parametros' => []],
        ], json_decode((string) $req->getBody(), true));
    }

    public function test_lote_le_numeros_filtrados_e_cancela(): void
    {
        $id = 'a1b2c3d4e5f6g7h8i9j0k1l2';
        $radar = $this->radar([
            new Response(200, [], json_encode(['data' => ['id' => $id, 'status' => 'processando']])),
            new Response(200, [], json_encode(['data' => [['ordem' => 1, 'status' => 'sem_saldo']], 'meta' => ['pagina' => 1, 'paginas' => 1, 'total' => 1]])),
            new Response(200, [], json_encode(['data' => ['id' => $id, 'status' => 'cancelado']])),
            new Response(409, [], json_encode(['error' => ['code' => 'lote_finalizado', 'message' => 'Este lote já terminou e não pode ser cancelado.']])),
        ]);

        $this->assertSame($id, $radar->mensagens()->lote($id)['id']);
        $numeros = $radar->mensagens()->numerosDoLote($id, 'sem_saldo');
        $this->assertSame('status=sem_saldo&page=1&per_page=100', $this->enviados[1]['request']->getUri()->getQuery());
        $this->assertSame('sem_saldo', $numeros['data'][0]['status']);
        $this->assertSame('cancelado', $radar->mensagens()->cancelarLote($id)['status']);
        $this->assertSame('/api/v2/mensagens/lotes/'.$id.'/cancelar', $this->enviados[2]['request']->getUri()->getPath());

        try {
            $radar->mensagens()->cancelarLote($id);
            $this->fail('lote terminado tem de recusar');
        } catch (Conflito $e) {
            $this->assertSame('lote_finalizado', $e->codigo);
        }
    }
}
