<?php

namespace RadarData\Recursos;

use RadarData\Transporte;

/**
 * Mensagens: SMS, WhatsApp, Messenger e Instagram no mesmo metodo, mudando so o `canal`.
 * Escopo `mensagens`, que NAO vem ligado por padrao no token. O SMS GASTA SALDO por
 * mensagem aceita, R$ 0,099 cada (`preco_milesimos` = 99); o saldo segue em centavos, entao
 * cada SMS debita 9 ou 10 centavos (`preco`). O que falha volta para o saldo. O WhatsApp cobra R$ 0,03 por mensagem
 * enviada ou recebida, e a tarifa da Meta vai direto na conta de WhatsApp do cliente.
 * Messenger e Instagram nao cobram por mensagem: cada pagina ou perfil conectado paga uma
 * mensalidade.
 *
 * No SMS o texto sai no alfabeto padrao das operadoras: acento sai antes do envio, e
 * emoji recusa a mensagem (`EntradaInvalida`, codigo `texto_invalido`), sem cobrar.
 *
 * `aceita` quer dizer que saiu para a operadora, nao que chegou no aparelho. No SMS a
 * operadora confirma depois: `entregue` (webhook `mensagem.entregue`, com `entregue_em`) ou
 * `nao_entregue` (webhook `mensagem.nao_entregue`), que CONTINUA COBRADA porque o envio
 * aconteceu. `falhou` (webhook `mensagem.falhou`) e sempre o que nao saiu, com o valor
 * devolvido.
 */
class Mensagens
{
    /** Nao saiu: o valor foi devolvido. */
    public const STATUS_FALHOU = 'falhou';

    public const STATUS_ACEITA = 'aceita';

    public const STATUS_ENTREGUE = 'entregue';

    /** So no SMS: saiu e foi cobrada, mas a operadora avisou que nao chegou. */
    public const STATUS_NAO_ENTREGUE = 'nao_entregue';

    public const CANAL_SMS = 'sms';

    public const CANAL_WHATSAPP = 'whatsapp';

    public const CANAL_MESSENGER = 'messenger';

    public const CANAL_INSTAGRAM = 'instagram';

    /** Messenger e Instagram: resposta de uma pessoa da equipe, ate 7 dias depois da ultima mensagem. */
    public const ETIQUETA_ATENDIMENTO_HUMANO = 'atendimento_humano';

    /** Categoria do modelo de WhatsApp, que define o preco da Meta. */
    public const CATEGORIA_MARKETING = 'marketing';

    public const CATEGORIA_UTILIDADE = 'utilidade';

    public const CATEGORIA_AUTENTICACAO = 'autenticacao';

    /** Situacao do modelo na analise da Meta. So `aprovado` pode ser enviado. */
    public const STATUS_DE_MODELO = [
        'aprovado', 'pendente', 'rejeitado', 'pausado', 'desativado', 'em_recurso', 'excluindo',
        'excluido', 'arquivado', 'desarquivado', 'limite_excedido', 'bloqueado', 'sinalizado',
    ];

    public const MODELO_APROVADO = 'aprovado';

    public const MODELO_PENDENTE = 'pendente';

    public const MODELO_REJEITADO = 'rejeitado';

    /** Por que a Meta rejeitou o modelo (`motivo_rejeicao`). */
    public const MOTIVOS_DE_REJEICAO = [
        'conteudo_abusivo', 'categoria_incorreta', 'formato_invalido', 'promocional', 'golpe',
        'conteudo_divergente', 'categoria_indisponivel',
    ];

    /** Nota de qualidade do numero ou do modelo (`qualidade`), ou `null` enquanto a Meta nao deu. */
    public const QUALIDADES = ['alta', 'media', 'baixa'];

    public const QUALIDADE_ALTA = 'alta';

    public const QUALIDADE_MEDIA = 'media';

    public const QUALIDADE_BAIXA = 'baixa';

    /**
     * Nivel do limite de envio (`limite.nivel`), em contatos unicos por 24 horas. E da conta de
     * WhatsApp Business: dois numeros da mesma conta mostram o mesmo.
     */
    public const NIVEIS_DE_LIMITE = ['250', '1k', '2k', '10k', '100k', 'ilimitado'];

    /** Vazao do numero (`vazao`). */
    public const VAZOES = ['padrao', 'alta'];

    /** Situacao do nome de exibicao na analise da Meta (`nome_status`). */
    public const STATUS_DO_NOME = ['aprovado', 'pendente', 'recusado', 'sem_nome'];

    /** Se a conta de WhatsApp pode mandar mensagem (`situacao_conta`). */
    public const SITUACOES_DA_CONTA = ['disponivel', 'limitada', 'bloqueada'];

    /** Status do lote (D-0159). `pausado` espera saldo ou a virada do dia, conforme `motivo`. */
    public const STATUS_DO_LOTE = ['processando', 'pausado', 'concluido', 'parcial', 'cancelado', 'interrompido'];

    /** O que aconteceu com cada numero do lote. `ignorado` e numero invalido ou repetido na lista. */
    public const STATUS_DO_NUMERO_DO_LOTE = ['pendente', 'processando', 'aceita', 'falhou', 'ignorado', 'sem_saldo', 'envio_incerto', 'limite_destino', 'limite_diario', 'cancelado'];

    public function __construct(private readonly Transporte $t) {}

    /**
     * Manda uma mensagem. No SMS e no WhatsApp, `$para` e um celular brasileiro
     * (`+5511999999999`, `11999999999` ou `(11) 99999-9999`); no SMS `$texto` tem ate 160
     * caracteres.
     *
     * A chave de idempotencia e GERADA quando voce nao passa uma, e e ela que torna seguro
     * repetir: a mesma chave devolve a primeira mensagem, sem mandar nem cobrar de novo, e
     * a de um envio que falhou devolve o mesmo erro. Para codigo de acesso, passe uma chave
     * sua ligada ao pedido (`pedido-48213-codigo`), de 1 a 80 caracteres.
     *
     * WhatsApp (`$canal = 'whatsapp'`): `$de` e o `id` do numero conectado por onde sai (sem
     * ele, o principal). Texto livre so dentro da janela de atendimento, 24 horas depois da
     * ultima mensagem da pessoa; fora dela, `$modelo` = `['nome' => ..., 'idioma' => 'pt_BR',
     * 'parametros' => [...]]`, aprovado na Meta. O modelo aceita ainda `cabecalho`
     * (`['texto' => ...]` ou `['link' => 'https://...', 'tipo' => 'imagem'|'video'|'documento']`,
     * o tipo deduzido pela extensao quando nao vem) e `botoes` (`[['indice' => 0, 'valor' =>
     * ..., 'tipo' => 'url'|'copiar_codigo']]`, `url` por padrao). Errado: `modelo_invalido`.
     * Cada mensagem, enviada ou recebida, custa R$ 0,03.
     *
     * Messenger e Instagram (`$canal = 'messenger'` ou `'instagram'`): `$para` e o id da
     * pessoa, o `de` da mensagem recebida, e `$de` e a pagina ou o perfil por onde sai, o
     * `conexao` dela. Texto ate 2000 (Messenger) ou 1000 (Instagram) caracteres, so ate 24
     * horas depois da ultima mensagem da pessoa (`fora_da_janela`); com `$etiqueta =
     * 'atendimento_humano'`, ate 7 dias. Sem cobranca por mensagem; mensalidade da pagina
     * em aberto e `SaldoInsuficiente` com `mensalidade_em_aberto`.
     *
     * Erro `envio_incerto` (`ErroDoServidor`, 504): nao confirmamos se saiu, e nao foi
     * cobrado. Reenviar com chave nova pode fazer a pessoa receber duas.
     *
     * A `mensagem` traz `id`, `canal`, `para` (mascarado), `status` (as constantes `STATUS_*`),
     * `erro`, `preco` (o que saiu do saldo NESTA mensagem, em centavos inteiros: no SMS, 9 ou 10)
     * e `preco_milesimos` (o preco unitario em milesimos de real, 99 = R$ 0,099); no SMS tambem `entregue_em`; no WhatsApp, Messenger e Instagram tambem `direcao`, `conexao` (o `id` do numero, da
     * pagina ou do perfil, que e o `$de` da resposta), `entregue_em` e `lida_em`. No WhatsApp,
     * ainda `janela` (`['aberta_por' => 'cliente', 'inicio' => ..., 'fim' => ...]`, ou `null`
     * para modelo mandado fora da janela) e `modelo_categoria` (`null` no texto livre).
     *
     * O `meta` traz `saldo` e `preco` em centavos, `preco_milesimos` e `sandbox`. Os webhooks
     * `mensagem.*` trazem a mesma mensagem, com `preco` e `preco_milesimos`.
     *
     * @return array{mensagem: array<string, mixed>, meta: array{saldo?: int, preco?: int, preco_milesimos?: int, sandbox?: bool}}
     */
    public function enviar(string $para, ?string $texto, ?string $chaveIdempotencia = null, string $canal = self::CANAL_SMS, ?string $de = null, ?array $modelo = null, ?string $etiqueta = null): array
    {
        $corpo = ['canal' => $canal, 'para' => $para];
        if ($modelo !== null) {
            $corpo['modelo'] = $modelo + ['idioma' => 'pt_BR', 'parametros' => []];
        } else {
            $corpo['texto'] = (string) $texto;
        }
        if ($de !== null && $de !== '') {
            $corpo['de'] = $de;
        }
        if ($etiqueta !== null && $etiqueta !== '') {
            $corpo['etiqueta'] = $etiqueta;
        }

        $r = $this->t->pedir(
            'POST',
            'mensagens',
            $corpo,
            chaveIdempotencia: $chaveIdempotencia ?: Consultas::chave(),
            envelope: true,
        );

        return ['mensagem' => $r['data'] ?? [], 'meta' => $r['meta'] ?? []];
    }

    /**
     * Manda SMS ou WhatsApp para uma lista de numeros numa chamada so (D-0159). A api so valida
     * e enfileira: os numeros saem depois, um por vez, no ritmo da conta (10 por minuto se ela
     * nao tiver outro), e cada um chega no webhook `mensagem.*` como no `enviar`. Volta o lote
     * com `status` = `processando`; acompanhe por `lote()` ou `numerosDoLote()`.
     *
     * `$destinatarios`: celulares (`'+5511999999999'`) ou, no WhatsApp, `['para' => ...,
     * 'parametros' => [...]]` com os parametros do modelo so daquele numero. Numero invalido ou
     * repetido fica `ignorado`, e o resto segue. No SMS, `$texto` (ate 160 caracteres); no
     * WhatsApp, so `$modelo` aprovado. `$ritmo`: `['por_minuto' => 5]` ou
     * `['intervalo_segundos' => 30]`, nunca mais rapido que o maximo da conta
     * (`EntradaInvalida` com `ritmo_invalido`).
     *
     * Cada numero e cobrado so quando sai. Sem saldo, ele nao sai nem paga, e o lote fecha
     * `parcial` ou pausa ate o saldo entrar, conforme a conta.
     *
     * A chave e GERADA quando voce nao passa uma; repetir com a mesma chave devolve o mesmo
     * lote, sem mandar nada de novo. Passe uma chave sua ligada a campanha.
     *
     * @param  list<string|array{para: string, parametros?: list<string>}>  $destinatarios
     * @return array<string, mixed> o lote: `id`, `canal`, `status`, `motivo`, `erro`, `total`, `contagem`, `intervalo_segundos`, `pausado_em`, `pausa_expira_em`, `retido_ate`, `criado_em`, `finalizado_em`, `sandbox`
     */
    public function enviarLote(array $destinatarios, ?string $texto = null, ?string $chaveIdempotencia = null, string $canal = self::CANAL_SMS, ?array $modelo = null, ?string $de = null, ?array $ritmo = null): array
    {
        $corpo = ['canal' => $canal, 'destinatarios' => array_values($destinatarios)];
        if ($modelo !== null) {
            $corpo['modelo'] = $modelo + ['idioma' => 'pt_BR', 'parametros' => []];
        } else {
            $corpo['texto'] = (string) $texto;
        }
        if ($de !== null && $de !== '') {
            $corpo['de'] = $de;
        }
        if ($ritmo !== null) {
            $corpo['ritmo'] = $ritmo;
        }

        return $this->t->pedir('POST', 'mensagens/lotes', $corpo, chaveIdempotencia: $chaveIdempotencia ?: Consultas::chave());
    }

    /**
     * Um lote, com quantos numeros em cada situacao (`contagem`).
     *
     * @return array<string, mixed>
     */
    public function lote(string $id): array
    {
        return $this->t->pedir('GET', 'mensagens/lotes/'.rawurlencode($id));
    }

    /**
     * Os lotes da conta, do mais novo para o mais antigo.
     *
     * @return array{data: list<array<string, mixed>>, meta: array<string, int>}
     */
    public function lotes(int $pagina = 1, int $porPagina = 25): array
    {
        return $this->t->pedir('GET', 'mensagens/lotes', null, ['page' => $pagina, 'per_page' => $porPagina], envelope: true);
    }

    /**
     * Os numeros de um lote, na ordem da lista: `ordem`, `para` (mascarado), `status`
     * (`STATUS_DO_NUMERO_DO_LOTE`), `erro`, `mensagem_id` e `processado_em`.
     *
     * @return array{data: list<array<string, mixed>>, meta: array<string, int>}
     */
    public function numerosDoLote(string $id, ?string $status = null, int $pagina = 1, int $porPagina = 100): array
    {
        $query = ['page' => $pagina, 'per_page' => $porPagina];
        if ($status !== null && $status !== '') {
            $query = ['status' => $status] + $query;
        }

        return $this->t->pedir('GET', 'mensagens/lotes/'.rawurlencode($id).'/itens', null, $query, envelope: true);
    }

    /**
     * Para o lote: o numero que ja esta saindo termina, e os que faltam ficam `cancelado`, sem
     * cobrar. Lote que ja terminou: `Conflito` com `lote_finalizado`.
     *
     * @return array<string, mixed>
     */
    public function cancelarLote(string $id): array
    {
        return $this->t->pedir('POST', 'mensagens/lotes/'.rawurlencode($id).'/cancelar');
    }

    /**
     * Os numeros de WhatsApp conectados (ativos, pendentes e com erro), com o que a Meta mede de
     * cada um, ja traduzido: `id` (o que vai em `$de`), `canal`, `numero` (mascarado), `nome`,
     * `status` (`ativo`, `pendente` ou `erro`), `principal`, `qualidade` (`QUALIDADES` ou `null`),
     * `limite` (`['nivel' => ..., 'contatos_24h' => ...]` ou `null`), `vazao`, `nome_status`,
     * `situacao_conta` e `atualizado_em`. Leitura do que a Radar Data guardou, sem chamar a Meta.
     * Mudanca chega nos webhooks `numero.qualidade`, `numero.limite` e `numero.situacao`.
     *
     * @return array<int, array<string, mixed>>
     */
    public function numeros(): array
    {
        return $this->t->pedir('GET', 'mensagens/numeros');
    }

    /**
     * Um numero pelo `id`. `NaoEncontrado` com `nao_encontrado` quando nao e da sua conta.
     *
     * @return array<string, mixed>
     */
    public function numero(string $id): array
    {
        return $this->t->pedir('GET', 'mensagens/numeros/'.rawurlencode($id));
    }

    /**
     * Os modelos de WhatsApp de um numero conectado (o principal, sem `$de`): `id`, `nome`,
     * `idioma`, `categoria`, `status` em portugues (`aprovado`, `pendente`, `rejeitado`...),
     * `motivo_rejeicao`, `qualidade`, `cabecalho`, `corpo`, `rodape`, `botoes`,
     * `autenticacao`, quantos `parametros` e o `texto` do corpo.
     *
     * @return array<int, array<string, mixed>>
     */
    public function modelos(?string $de = null): array
    {
        return $this->t->pedir('GET', 'mensagens/modelos', null, self::query($de));
    }

    /**
     * Um modelo pelo `id`. `NaoEncontrado` com `modelo_nao_encontrado` quando nao existe no numero.
     *
     * @return array<string, mixed>
     */
    public function modelo(string $id, ?string $de = null): array
    {
        return $this->t->pedir('GET', 'mensagens/modelos/'.rawurlencode($id), null, self::query($de));
    }

    /**
     * Cria um modelo e manda para a analise da Meta: volta com `status` = `pendente`, e o
     * resultado chega no webhook `modelo.status`.
     *
     * `$modelo`: `nome` (minusculas, numeros e `_`), `idioma` (`pt_BR` por padrao),
     * `categoria` (`CATEGORIA_*`), `cabecalho` (`['tipo' => 'texto', 'texto' => ..., 'exemplo'
     * => [...]]` ou `['tipo' => 'imagem'|'video'|'documento', 'arquivo_id' => ...]`), `corpo`
     * (`['texto' => ..., 'exemplos' => [...]]`, obrigatorio fora de autenticacao), `rodape`
     * (`['texto' => ...]`), `botoes` (`resposta_rapida`, `url`, `telefone`, `copiar_codigo`)
     * e, so na categoria `autenticacao`, `autenticacao` (`['recomendacao_seguranca' => true,
     * 'expira_minutos' => 10]`).
     *
     * Campo errado volta `EntradaInvalida` com `modelo_invalido` e o motivo de cada campo em
     * `$e->corpo['error']['campos']`, sem chamar a Meta; a Meta recusando volta `meta_recusou`.
     * So com token de producao (`somente_producao`). Nao repete sozinho: criar nao tem
     * idempotencia.
     *
     * @param  array<string, mixed>  $modelo
     * @return array<string, mixed>
     */
    public function criarModelo(array $modelo, ?string $de = null): array
    {
        $corpo = $modelo + ['idioma' => 'pt_BR'];
        if ($de !== null && $de !== '') {
            $corpo['de'] = $de;
        }

        return $this->t->pedir('POST', 'mensagens/modelos', $corpo);
    }

    /**
     * Troca o conteudo do modelo (os mesmos campos de `criarModelo`); nome e idioma nao mudam
     * e, sem `categoria`, fica a atual. So aprovado, rejeitado ou pausado (`Conflito` com
     * `modelo_nao_editavel`), e o aprovado so uma vez por dia e dez por mes, regra da Meta.
     * Volta para a analise (`pendente`).
     *
     * @param  array<string, mixed>  $conteudo
     * @return array<string, mixed>
     */
    public function editarModelo(string $id, array $conteudo, ?string $de = null): array
    {
        if ($de !== null && $de !== '') {
            $conteudo['de'] = $de;
        }

        return $this->t->pedir('PUT', 'mensagens/modelos/'.rawurlencode($id), $conteudo);
    }

    /**
     * Exclui o modelo so naquele idioma.
     *
     * @return array{id: string, nome: string, idioma: ?string, status: string}
     */
    public function excluirModelo(string $id, ?string $de = null): array
    {
        return $this->t->pedir('DELETE', 'mensagens/modelos/'.rawurlencode($id), null, self::query($de));
    }

    /**
     * Sobe o arquivo de exemplo do cabecalho de midia: JPEG ou PNG ate 5 MB, MP4 ou PDF ate
     * 10 MB. O `arquivo_id` vai em `cabecalho.arquivo_id`. Fora disso, `EntradaInvalida` com
     * `arquivo_invalido`.
     *
     * @param  string|resource  $arquivo  caminho do arquivo ou um recurso ja aberto
     * @return array{arquivo_id: string, tipo: string}
     */
    public function subirArquivoDeModelo(mixed $arquivo, ?string $nomeArquivo = null, ?string $de = null): array
    {
        if (is_string($arquivo)) {
            $nomeArquivo ??= basename($arquivo);
            $conteudo = @fopen($arquivo, 'r');
            if ($conteudo === false) {
                throw new \InvalidArgumentException("Não foi possível abrir o arquivo {$arquivo}.");
            }
        } elseif (is_resource($arquivo)) {
            $conteudo = $arquivo;
        } else {
            throw new \InvalidArgumentException('Passe o caminho do arquivo ou um recurso aberto.');
        }

        return $this->t->pedir(
            'POST',
            'mensagens/modelos/arquivo',
            query: self::query($de),
            multipart: [['name' => 'arquivo', 'contents' => $conteudo, 'filename' => $nomeArquivo ?? 'arquivo']],
        );
    }

    /** @return array<string, string> */
    private static function query(?string $de): array
    {
        return $de !== null && $de !== '' ? ['de' => $de] : [];
    }

    /**
     * As mensagens da conta, da mais nova para a mais antiga, sem o texto.
     *
     * @return array{data: array<int, array<string, mixed>>, meta: array{pagina?: int, paginas?: int, total?: int}}
     */
    public function listar(int $pagina = 1, int $porPagina = 25): array
    {
        return $this->t->pedir('GET', 'mensagens', null, ['page' => $pagina, 'per_page' => $porPagina], envelope: true);
    }

    /**
     * Uma mensagem, com o `texto` enviado. Depois de 30 dias o texto vem `null`. Traz `preco`
     * (centavos que sairam do saldo nesta mensagem) e `preco_milesimos` (o preco unitario).
     *
     * @return array<string, mixed>
     */
    public function obter(string $id): array
    {
        return $this->t->pedir('GET', 'mensagens/'.rawurlencode($id));
    }
}
