<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Services\BlowfishService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

class BlowfishPerformanceTest extends TestCase
{
  public function test_encryption_performance_benchmark()
  {
    $blowfish = new BlowfishService();
    $user = User::factory()->create();

    $testCases = [
      '100KB PDF' => str_repeat('A', 100 * 1024),
      '500KB DOCX' => str_repeat('B', 500 * 1024),
      '1MB XLSX' => str_repeat('C', 1024 * 1024),
      '5MB Image' => str_repeat('D', 5 * 1024 * 1024),
    ];

    echo "\n\n========== BLOWFISH PERFORMANCE BENCHMARK ==========\n";
    echo "System: PHP " . PHP_VERSION . " | OpenSSL " . OPENSSL_VERSION_TEXT . "\n";
    echo "Cipher: bf-cbc (Blowfish-CBC)\n";
    echo "Key Length: 256-bit | IV Length: 64-bit\n";
    echo "====================================================\n\n";

    foreach ($testCases as $label => $data) {
      echo "Testing: {$label}\n";

      $encryptionTimes = [];
      $decryptionTimes = [];

      // Run 10 iterations
      for ($i = 0; $i < 10; $i++) {
        // Test Encryption
        $startEnc = hrtime(true);
        $encrypted = $blowfish->encrypt($data, $user->id);
        $encryptionTimes[] = (hrtime(true) - $startEnc) / 1e9;

        // Test Decryption
        $startDec = hrtime(true);
        $decrypted = $blowfish->decrypt($encrypted['ciphertext'], $encrypted['iv'], $user->id);
        $decryptionTimes[] = (hrtime(true) - $startDec) / 1e9;

        // Verify integrity
        $this->assertEquals($data, $decrypted);
      }

      $medianEnc = $this->median($encryptionTimes);
      $medianDec = $this->median($decryptionTimes);

      echo "  Encryption: " . number_format($medianEnc, 6) . " seconds\n";
      echo "  Decryption: " . number_format($medianDec, 6) . " seconds\n";
      echo "  Integrity: ✓ Verified\n\n";
    }

    echo "====================================================\n";
    echo "Benchmark completed successfully!\n";
    echo "All data encrypted and decrypted without corruption.\n\n";

    $this->assertTrue(true);
  }

  private function median(array $arr): float
  {
    sort($arr);
    $count = count($arr);
    $middle = (int) floor(($count - 1) / 2);

    if ($count % 2) {
      return $arr[$middle];
    } else {
      return ($arr[$middle] + $arr[$middle + 1]) / 2;
    }
  }
}
