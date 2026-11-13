<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Error saat berkomunikasi dengan AI Microservice (Nome).
 * Pesan di sini aman ditampilkan ke pengguna.
 */
class NomeServiceException extends RuntimeException
{
    
}