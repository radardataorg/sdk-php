<?php

namespace RadarData\Recursos;

use RadarData\Dados\Endereco;
use RadarData\Erros\EntradaInvalida;
use RadarData\Transporte;

/**
 * Consulta de CEP gratuita, sem token e sem gastar saldo. Funciona até sem conta:
 *
 *     $endereco = (new RadarData())->cep()->buscar('01001-000');
 *
 * Limite de 60 consultas por minuto por IP; acima disso vem `MuitasTentativas`.
 */
class Cep
{
    public function __construct(private readonly Transporte $t) {}

    /**
     * O endereço do CEP, ou `null` quando o CEP não existe.
     *
     * Aceita `01001000` e `01001-000`. Formato diferente volta `EntradaInvalida` sem sair
     * para a rede. Quando nenhuma das fontes do RadarData responde, vem `ErroDoServidor`
     * (503): não é o mesmo que "não existe", e vale tentar de novo depois.
     */
    public function buscar(string $cep): ?Endereco
    {
        $cep = trim($cep);
        if (! preg_match('/^\d{5}-?\d{3}$/', $cep) || str_replace('-', '', $cep) === '00000000') {
            throw new EntradaInvalida('CEP inválido: use 8 dígitos, com ou sem hífen.', 'cep_invalido');
        }

        $corpo = $this->t->publico('cep/v1/'.str_replace('-', '', $cep));

        return $corpo === null ? null : Endereco::de($corpo);
    }
}
