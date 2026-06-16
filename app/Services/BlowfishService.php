<?php

namespace App\Services;

class BlowfishService
{
    private string $cipher = 'bf-cbc';
    private string $masterKey;
    
    public function __construct()
    {
        $encoded = config('app.blowfish_master_key');
        
        if (!$encoded) {
            throw new \RuntimeException('BLOWFISH_MASTER_KEY not configured in .env');
        }
        
        $this->masterKey = base64_decode($encoded);
        
        if (strlen($this->masterKey) !== 32) {
            throw new \RuntimeException('BLOWFISH_MASTER_KEY must be 32 bytes (256-bit)');
        }
    }
    
    /**
     * Derive user-specific encryption key menggunakan HKDF (RFC 5869)
     * 
     * @param int $userId
     * @return string Binary key (32 bytes)
     */
    private function deriveUserKey(int $userId): string
    {
        return hash_hkdf(
            'sha256',                   // Hash algorithm
            $this->masterKey,           // Input key material
            32,                         // Output length (256-bit)
            'blowfish-user-key',        // Info/context string
            (string)$userId             // Salt (user ID)
        );
    }
    
    /**
     * Encrypt data dengan Blowfish menggunakan user-specific key
     * 
     * @param string $data Plaintext data
     * @param int $userId User ID untuk derive key
     * @return array ['ciphertext' => base64_string, 'iv' => base64_string]
     * @throws \RuntimeException
     */
    public function encrypt(string $data, int $userId): array
    {
        $userKey = $this->deriveUserKey($userId);
        
        // Get IV length untuk Blowfish (8 bytes)
        $ivLength = openssl_cipher_iv_length($this->cipher);
        
        // Generate random IV
        $iv = openssl_random_pseudo_bytes($ivLength);
        
        // Encrypt data
        $encrypted = openssl_encrypt(
            $data,
            $this->cipher,
            $userKey,
            OPENSSL_RAW_DATA,  // Return raw binary
            $iv
        );
        
        if ($encrypted === false) {
            throw new \RuntimeException('Encryption failed: ' . openssl_error_string());
        }
        
        return [
            'ciphertext' => base64_encode($encrypted),
            'iv' => base64_encode($iv),
        ];
    }
    
    /**
     * Decrypt ciphertext dengan Blowfish menggunakan user-specific key
     * 
     * @param string $ciphertext Base64-encoded ciphertext
     * @param string $iv Base64-encoded IV
     * @param int $userId User ID untuk derive key
     * @return string Decrypted plaintext
     * @throws \RuntimeException
     */
    public function decrypt(string $ciphertext, string $iv, int $userId): string
    {
        $userKey = $this->deriveUserKey($userId);
        
        // Decrypt data
        $decrypted = openssl_decrypt(
            base64_decode($ciphertext),
            $this->cipher,
            $userKey,
            OPENSSL_RAW_DATA,
            base64_decode($iv)
        );
        
        if ($decrypted === false) {
            throw new \RuntimeException('Decryption failed: ' . openssl_error_string());
        }
        
        return $decrypted;
    }
    
    /**
     * Get cipher information (untuk debugging/logging)
     */
    public function getCipherInfo(): array
    {
        return [
            'cipher' => $this->cipher,
            'block_size' => 64, // Blowfish block size in bits
            'key_length' => strlen($this->masterKey) * 8, // in bits
            'iv_length' => openssl_cipher_iv_length($this->cipher),
        ];
    }
}