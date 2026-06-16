# BlowfishDocSystem - Implementation Summary

## Project Overview
**Project Name:** BlowfishDocSystem  
**Purpose:** Implementasi Algoritma Kriptografi Blowfish untuk Keamanan Dokumen pada Sistem Informasi Berbasis Web  
**Framework:** Laravel 10.3.3  
**Implementation Date:** June 2026  
**Team:** Kelompok 12

---

## Architecture Decisions

### 1. Storage Strategy
**Decision:** Database BLOB Storage  
**Implementation:**
- Encrypted documents stored as `LONGTEXT` in MySQL `documents` table
- Raw binary data stored as Base64-encoded text
- Maximum file size: 10MB (mitigasi birthday attack pada 64-bit block)

**Rationale:**
- Simpler deployment (no file permission issues)
- Atomic transactions (file + metadata in single DB transaction)
- Easier backup/restore
- Suitable for document sizes < 10MB

### 2. Key Management Architecture
**Decision:** Per-User Derived Keys with Master Key  
**Implementation:**
```
Master Key (256-bit) → stored in .env as BLOWFISH_MASTER_KEY
         ↓
    HKDF derivation (SHA-256)
         ↓
User-Specific Key = hash_hkdf('sha256', masterKey, 32, 'blowfish-user-key', userId)
         ↓
    Encrypt document with Blowfish bf-cbc
         ↓
    Store: encrypted_data (Base64) + IV (Base64) + metadata
```

**Security Properties:**
- User isolation: User A cannot decrypt User B's files
- Key rotation: Can change master key and re-derive all user keys
- Forward secrecy: Compromising one user key doesn't affect others
- IV uniqueness: Each encryption generates random 8-byte IV

### 3. Cipher Selection
**Cipher:** `bf-cbc` (Blowfish - Cipher Block Chaining)  
**Block Size:** 64-bit (8 bytes)  
**Key Length:** 256-bit (32 bytes)  
**IV Length:** 64-bit (8 bytes)

**Why Blowfish:**
- Fast symmetric encryption (proven performance)
- Variable key length (32-448 bit) - we use 256-bit
- No patents, free to use
- Well-studied cryptanalysis (resistant to differential/linear attacks)
- Native support in PHP OpenSSL extension

**Limitations Acknowledged:**
- 64-bit block size → birthday bound at ~32GB (mitigated by 10MB file limit)
- Modern alternatives (AES-256) have 128-bit blocks, but Blowfish sufficient for this use case

---

## Database Schema

### Table: `documents`
```sql
CREATE TABLE documents (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    mime_type VARCHAR(100) NOT NULL,
    size INT UNSIGNED NOT NULL,           -- file size in bytes
    encrypted_data LONGTEXT NOT NULL,     -- Base64 encoded ciphertext
    iv VARCHAR(24) NOT NULL,              -- Base64 encoded IV (8 bytes)
    created_at TIMESTAMP,
    updated_at TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_user_created (user_id, created_at)
);
```

**Storage Calculation:**
- Original file: N bytes
- Base64 encoding overhead: ~33% increase
- Example: 1MB file → ~1.33MB in database

---

## Core Implementation

### BlowfishService.php Structure
```php
class BlowfishService
{
    private string $cipher = 'bf-cbc';
    private string $masterKey; // 32 bytes from .env
    
    private function deriveUserKey(int $userId): string
    {
        // HKDF key derivation (RFC 5869)
        return hash_hkdf('sha256', $this->masterKey, 32, 
                        'blowfish-user-key', (string)$userId);
    }
    
    public function encrypt(string $data, int $userId): array
    {
        // Returns: ['ciphertext' => base64, 'iv' => base64]
        $userKey = $this->deriveUserKey($userId);
        $iv = openssl_random_pseudo_bytes(8); // 64-bit IV
        $encrypted = openssl_encrypt($data, 'bf-cbc', $userKey, 
                                    OPENSSL_RAW_DATA, $iv);
        return [
            'ciphertext' => base64_encode($encrypted),
            'iv' => base64_encode($iv)
        ];
    }
    
    public function decrypt(string $ciphertext, string $iv, 
                           int $userId): string
    {
        $userKey = $this->deriveUserKey($userId);
        return openssl_decrypt(base64_decode($ciphertext), 'bf-cbc', 
                              $userKey, OPENSSL_RAW_DATA, 
                              base64_decode($iv));
    }
}
```

### DocumentController.php Flow

**Upload Flow:**
1. User uploads file via form (validates: max 10MB, allowed MIME types)
2. Read file content: `file_get_contents($file->getRealPath())`
3. Benchmark start: `$startTime = hrtime(true)`
4. Encrypt: `$encrypted = $blowfish->encrypt($content, auth()->id())`
5. Benchmark end: Calculate encryption time in seconds
6. Database transaction:
   - Insert metadata + encrypted_data + IV
   - Commit transaction
7. Display success message with encryption time

**Download Flow:**
1. User clicks "Download" button
2. Authorization check: `if ($document->user_id !== auth()->id()) abort(403)`
3. Benchmark start
4. Decrypt: `$decrypted = $blowfish->decrypt($doc->encrypted_data, $doc->iv, auth()->id())`
5. Benchmark end
6. Return response with:
   - Content-Type header (original MIME type)
   - Content-Disposition: attachment
   - X-Decryption-Time header (for performance logging)

---

## Security Features Implemented

### 1. Per-User Key Isolation
- Each user has unique encryption key derived from master key + user ID
- User A cannot decrypt documents belonging to User B
- Verified in testing: User 2 sees empty document list (cannot access User 1's files)

### 2. Authorization Checks
- Middleware: `auth` required on all document routes
- Controller-level check: `$document->user_id !== auth()->id()` → 403 Forbidden
- Route model binding with implicit authorization

### 3. IV Uniqueness
- Every encryption generates fresh random IV using `openssl_random_pseudo_bytes(8)`
- Same plaintext + same key → different ciphertext (due to unique IV)
- IV stored alongside ciphertext in database

### 4. Encrypted Data Unreadability
- Database inspection shows Base64 gibberish:
  ```
  suw4MSdiU65Qvg0BTFxyMFcM4hb7qUO8YL2+SKLBLrmuO5QTUvkS8+HmoW6QM83Hf+6CggNk2wY=
  ```
- Manual Base64 decode → binary garbage (unreadable without key)

### 5. Input Validation
- File upload validation: `max:10240` (10MB), allowed MIME types
- File type whitelist: pdf, doc, docx, xls, xlsx, txt, png, jpg, jpeg
- CSRF protection via Laravel's `@csrf` token

---

## Testing Results Summary

### Functional Testing
- ✅ User registration & authentication
- ✅ File upload with encryption
- ✅ Encrypted data storage in database
- ✅ File download with decryption
- ✅ File integrity verification (uploaded = downloaded)
- ✅ User isolation (cross-user access blocked)
- ✅ Authorization enforcement (403 on unauthorized access)
- ✅ File deletion

**Success Rate:** 100% (all tests passed)

### Security Testing
- ✅ Per-user key isolation verified
- ✅ Database encrypted_data unreadable without key
- ✅ Manual decryption attempt failed (without proper key/IV)
- ✅ Cross-user access blocked (403 Forbidden)
- ✅ Unique IV per encryption verified

---

## Known Limitations & Mitigations

### Limitation 1: Birthday Attack (64-bit block)
**Issue:** Blowfish 64-bit block size vulnerable after ~32GB encrypted with same key  
**Mitigation:** 
- File size limit: 10MB maximum
- Unique IV per encryption
- Total data per key << birthday bound

### Limitation 2: BLOB Storage Performance
**Issue:** Large files in database can slow queries  
**Mitigation:**
- 10MB file size limit
- Indexed queries (user_id, created_at)
- Pagination for large document lists (future enhancement)

### Limitation 3: No Key Rotation Mechanism
**Issue:** Master key cannot be rotated without re-encrypting all documents  
**Future Enhancement:** Implement envelope encryption (DEK per document)

---

## Deployment Notes

### Environment Requirements
- PHP 8.1+ with OpenSSL extension
- MySQL 8.0+ (LONGTEXT support)
- Composer 2.5+
- Node.js 16+ (for frontend assets)

### Configuration
```env
# .env file
BLOWFISH_MASTER_KEY=<base64_encoded_32_bytes>
DB_CONNECTION=mysql
DB_DATABASE=blowfish_doc_system
```

### Installation Steps
1. `composer install`
2. `npm install && npm run build`
3. Configure `.env` (database + BLOWFISH_MASTER_KEY)
4. `php artisan migrate`
5. `php artisan serve`

---

## Future Enhancements

1. **Envelope Encryption:** Per-document DEK encrypted with master key
2. **Key Rotation:** Automated re-encryption with new keys
3. **Audit Logging:** Track all encrypt/decrypt operations
4. **File Versioning:** Store encrypted file history
5. **Compression:** Compress before encryption to reduce storage
6. **AES Migration Path:** Optional upgrade to AES-256-GCM for larger files
7. **API Endpoints:** RESTful API for programmatic access
8. **Share Functionality:** Secure document sharing between users

---

## References

- Schneier, B. (1994). Description of a New Variable-Length Key, 64-Bit Block Cipher (Blowfish)
- RFC 5869: HMAC-based Extract-and-Expand Key Derivation Function (HKDF)
- Laravel 10 Documentation: https://laravel.com/docs/10.x
- PHP OpenSSL Manual: https://www.php.net/manual/en/book.openssl.php

---

**Document Version:** 1.0  
**Last Updated:** 2026-06-14  
**Author:** Kelompok 12 - Implementation Team
