<?php

namespace RadarData\Recursos;

use RadarData\Transporte;

/**
 * Motor de Analises. Escopo `analises`. GASTA SALDO.
 *
 * E ASSINCRONO: criar devolve o id e o resultado chega por webhook. Consultar
 * em laco funciona, mas o webhook e o caminho previsto; veja
 * `RadarData\Webhooks\Assinatura` para conferir que o aviso e nosso.
 *
 * COBRANCA (o contrato nao mudou, so o significado de `preco`): a analise
 * nao tem preco fixo. Ela cobra a soma das consultas que usou, cada uma pelo
 * preco que a sua conta paga nela avulsa, mais R$ 0,05 de taxa de uso.
 * Consulta reaproveitada, sem consultar de novo, nao entra na conta. Ao criar,
 * reserva o teto (todas as consultas que o produto pode fazer mais a taxa);
 * ao fechar, cobra so o que usou e devolve o resto ao saldo, num lancamento
 * de origem `ACERTO` no extrato. O campo `preco`, inteiro em centavos, e o
 * valor reservado enquanto a analise esta aberta e o valor final depois de
 * decidida, expirada ou com erro. Analise que fecha sem entregar nenhuma
 * consulta devolve tudo, taxa inclusive.
 */
class Analises
{
    public function __construct(private readonly Transporte $t) {}

    /**
     * @return array<int, array<string, mixed>> Produtos liberados para esta conta.
     *                                          O `preco` de cada um e o teto, em centavos: o que a
     *                                          analise reserva ao ser criada. A cobranca final e a
     *                                          soma do que ela usar, mais a taxa de uso.
     */
    public function produtos(): array
    {
        return $this->t->pedir('GET', 'analises/produtos');
    }

    /**
     * @param  array<string, mixed>  $campos  a entrada que o produto pede
     * @param  array<string, mixed>  $opcoes  finalidade, webhook_url
     * @return array<string, mixed>
     */
    public function criar(
        string $slug,
        array $campos,
        array $opcoes = [],
        ?string $chaveIdempotencia = null,
    ): array {
        return $this->t->pedir(
            'POST',
            'analises/'.rawurlencode($slug),
            ['campos' => $campos] + $opcoes,
            chaveIdempotencia: $chaveIdempotencia ?: Consultas::chave(),
        );
    }

    /**
     * @return array<string, mixed> A analise. `preco` (centavos) e o reservado enquanto ela
     *                              esta aberta e o valor final depois que fecha.
     */
    public function mostrar(string $id): array
    {
        return $this->t->pedir('GET', 'analises/'.rawurlencode($id));
    }

    /**
     * Responde a analise que parou esperando voce (`pendencia.tipo` = `manual`).
     *
     * O corpo e `acao`, e nao os campos de `pendencia.campos`: aqueles
     * descrevem o formulario que voce mostra para uma pessoa. Ate a 0.3.0
     * este metodo mandava `decisao`, e a api recusava toda chamada com 422.
     *
     * Ao aprovar, a resposta ja traz o proximo passo: quando e a prova de
     * vida, `pendencia.url` vem aqui, e nao num webhook separado.
     *
     * @param  string  $acao  `aprovar` ou `recusar`
     * @param  string|null  $motivo  obrigatorio ao recusar
     * @param  string|null  $responsavel  quem do seu time decidiu; alguns produtos exigem
     * @return array<string, mixed>
     */
    public function decidir(string $id, string $acao, ?string $motivo = null, ?string $responsavel = null): array
    {
        return $this->t->pedir('POST', 'analises/'.rawurlencode($id).'/decisao', array_filter([
            'acao' => strtolower($acao),
            'motivo' => $motivo,
            'responsavel' => $responsavel,
        ], fn ($v) => $v !== null));
    }

    /**
     * Renova o link de verificacao da analise que espera o titular
     * (`pendencia.tipo` = `verify`): o mesmo link, com prazo novo contado
     * de agora. Sem `$minutos`, vale a validade do fluxo; entre 5 e 1440.
     * Nao cobra nada. O prazo novo vem em `pendencia.expires_at`.
     *
     * @return array<string, mixed>
     */
    public function renovarVerify(string $id, ?int $minutos = null): array
    {
        $corpo = $minutos !== null ? ['expires_in_minutes' => $minutos] : null;

        return $this->t->pedir('POST', 'analises/'.rawurlencode($id).'/verify/renovar', $corpo);
    }

    /**
     * Link novo de verificacao para a analise que fechou porque o titular
     * deixou o link vencer, cancelou ou nao passou. A analise volta para a
     * verificacao sem refazer o que veio antes e sem cobrar o produto de
     * novo; a sessao nova cobra so o que o titular fizer nela. O link vem
     * em `pendencia.url` nesta resposta.
     *
     * Vale para analise REPROVADA, ate 7 dias depois de criada e ate 3 links
     * novos por analise. Verificacao aprovada ou em revisao manual, e analise
     * em REVISAO, respondem `Conflito`.
     *
     * @return array<string, mixed>
     */
    public function novoLinkVerify(string $id): array
    {
        return $this->t->pedir('POST', 'analises/'.rawurlencode($id).'/verify/novo');
    }

    /** @return array<string, mixed> */
    public function monitorar(string $slug, array $campos, array $opcoes = []): array
    {
        return $this->t->pedir('POST', 'analises/monitorar/'.rawurlencode($slug), ['campos' => $campos] + $opcoes);
    }

    /** @return array<int, array<string, mixed>> */
    public function monitoramentos(): array
    {
        return $this->t->pedir('GET', 'analises/monitoramentos');
    }

    /** @return array<string, mixed> */
    public function cancelarMonitoramento(string $id): array
    {
        return $this->t->pedir('DELETE', 'analises/monitoramentos/'.rawurlencode($id));
    }
}
