<?php

namespace RadarData\Dados;

/**
 * Endereço de um CEP, com os campos das APIs de CEP mais usadas. Campo que não existe vem vazio,
 * nunca nulo, como na API.
 */
class Endereco
{
    public function __construct(
        /** Com hífen: `01001-000`. */
        public readonly string $cep,
        public readonly string $logradouro,
        public readonly string $complemento,
        public readonly string $bairro,
        /** Cidade. */
        public readonly string $localidade,
        public readonly string $uf,
        /** Código IBGE do município, com 7 dígitos. Vazio quando a fonte não traz. */
        public readonly string $ibge,
    ) {}

    /** @param array<string, mixed> $d */
    public static function de(array $d): self
    {
        $texto = fn (string $k) => (string) ($d[$k] ?? '');

        return new self(
            cep: $texto('cep'),
            logradouro: $texto('logradouro'),
            complemento: $texto('complemento'),
            bairro: $texto('bairro'),
            localidade: $texto('localidade'),
            uf: $texto('uf'),
            ibge: $texto('ibge'),
        );
    }

    /** @return array{cep: string, logradouro: string, complemento: string, bairro: string, localidade: string, uf: string, ibge: string} */
    public function paraArray(): array
    {
        return get_object_vars($this);
    }
}
