<?php
declare(strict_types=1);
const PONTO_API = true;
require __DIR__ . '/../includes/bootstrap.php';

// O cliente não envia horário algum: o servidor registra a hora atual.
api_mark('lunch_start');
