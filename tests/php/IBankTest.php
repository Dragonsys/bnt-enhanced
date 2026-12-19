<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\SchedulerTasks;
use BNT\Models\IBank;

/** Intergalactic Bank settings (config `ibank`), the loan limit, the interest task and the bank page. */
class IBankTest extends DbTestCase
{
    private static int $port = 0;
    private static string $jar = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (self::$skip) {
            return;
        }
        $root = dirname(__DIR__, 2);
        try {
            self::$port = HttpServers::start($root . '/public', $root . '/public/router.php', [
                'DB_HOST' => self::$config['database']['host'], 'DB_PORT' => (string)self::$config['database']['port'],
                'DB_NAME' => self::$dbName, 'DB_USER' => self::$config['database']['username'], 'DB_PASS' => self::$config['database']['password'],
                'NPC_GRAPH_CACHE' => sys_get_temp_dir() . '/bnt_web_graph_' . self::$dbName . '.json',
                'display_errors' => '1',
            ], $root);
        } catch (\Throwable $e) {
            self::$skip = $e->getMessage();
        }
    }

    public static function tearDownAfterClass(): void
    {
        HttpServers::stop(self::$port);
        @unlink(sys_get_temp_dir() . '/bnt_web_graph_' . self::$dbName . '.json');
        parent::tearDownAfterClass();
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(12);
        self::$jar = tempnam(sys_get_temp_dir(), 'bntjar');
    }

    public function tearDown(): void
    {
        @unlink(self::$jar);
    }

    private function account(int $id): array
    {
        return $this->db()->fetchOne('SELECT balance, loan FROM ibank_accounts WHERE ship_id = :id', ['id' => $id]);
    }

    private function setAccount(int $id, int $balance, int $loan): void
    {
        $this->db()->execute('UPDATE ibank_accounts SET balance = :b, loan = :l WHERE ship_id = :id', ['b' => $balance, 'l' => $loan, 'id' => $id]);
    }

    private function tasks(array $ibank): SchedulerTasks
    {
        $config = self::$config;
        $config['ibank'] = $ibank + ($config['ibank'] ?? []);
        return new SchedulerTasks(self::$db, $config);
    }

    public function testConfigHasEveryBankSetting(): void
    {
        $cfg = self::$config['ibank'] ?? null;
        $this->assertTrue(is_array($cfg), 'config has an ibank block');
        foreach (array_keys(IBank::DEFAULTS) as $key) {
            $this->assertTrue(array_key_exists($key, $cfg), "ibank.$key is set");
        }
        $s = IBank::settings(self::$config);
        $this->assertTrue($s['interest'] > 0 && $s['loan_interest'] > $s['interest'], 'loans cost more than deposits earn');
        $this->assertTrue($s['loan_limit'] > 0 && $s['loan_limit'] <= 1, 'loan limit is a share of net worth');
        // A config without the block still works, on the defaults; bad values are clamped.
        $this->assertSame(IBank::DEFAULTS['transfer_fee'], IBank::settings([])['transfer_fee']);
        $this->assertSame(0.0, IBank::settings(['ibank' => ['loan_fee' => -1]])['loan_fee']);
        // The score is the square root of net worth, so the loan limit works from its square.
        $this->assertSame(10000, IBank::netWorth(50));
        $this->assertSame(250000, IBank::netWorth(500));
        $this->assertSame(10000, IBank::netWorth(0));
        $this->assertSame(2500, IBank::calculateLoanLimit(10000, 0.25));
    }

    public function testLoansStayWithinTheLimitIncludingWhatIsAlreadyOwed(): void
    {
        // A score of 400 is a net worth of 160,000 (the score is its square root).
        $me = $this->makePlayer('Borrower', ['score' => 400]);
        $this->setAccount($me, 0, 0);
        $bank = new IBank($this->db());
        // 25% of 160,000 = 40,000.
        $r = $bank->takeLoan($me, 40001, 0.10, 0.25);
        $this->assertFalse($r['success']);
        $this->assertContains('40,000', $r['error']);

        $r = $bank->takeLoan($me, 24000, 0.10, 0.25);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame(['balance' => 21600, 'loan' => 24000], array_map('intval', $this->account($me)), '10% fee kept back');

        // Only 16,000 of the limit is left.
        $r = $bank->takeLoan($me, 16001, 0.10, 0.25);
        $this->assertFalse($r['success'], 'a second loan cannot go past the limit');
        $this->assertContains('16,000 still available', $r['error']);
        $this->assertTrue($bank->takeLoan($me, 16000, 0.10, 0.25)['success']);
        $this->assertFalse($bank->takeLoan($me, 1, 0.10, 0.25)['success'], 'the limit is used up');

        // Repaying frees the limit again.
        $this->assertTrue($bank->repayLoan($me, 12000)['success']);
        $this->assertTrue($bank->takeLoan($me, 12000, 0.10, 0.25)['success']);

        // A low score still gets the minimum net worth.
        $poor = $this->makePlayer('Poor', ['score' => 0]);
        $this->setAccount($poor, 0, 0);
        $this->assertFalse($bank->takeLoan($poor, 2501, 0.10, 0.25)['success']);
        $this->assertTrue($bank->takeLoan($poor, 2500, 0.10, 0.25)['success']);
    }

    public function testInterestTaskPaysDepositsAndChargesLoans(): void
    {
        $saver = $this->makePlayer('Saver');
        $debtor = $this->makePlayer('Debtor');
        $broke = $this->makePlayer('Broke');
        $this->setAccount($saver, 1000000, 0);
        $this->setAccount($debtor, 0, 500000);
        $this->setAccount($broke, 0, 0);

        $msg = $this->tasks(['interest' => 0.0003, 'loan_interest' => 0.001])->igbInterest();
        $this->assertSame(['balance' => 1000300, 'loan' => 0], array_map('intval', $this->account($saver)));
        $this->assertSame(['balance' => 0, 'loan' => 500500], array_map('intval', $this->account($debtor)));
        $this->assertSame(['balance' => 0, 'loan' => 0], array_map('intval', $this->account($broke)));
        $this->assertContains('Applied interest to 1 bank accounts', $msg);
        $this->assertContains('charged loan interest on 1 loans', $msg);

        // Missed ticks compound: 1,000,000 at 1% for 3 cycles = 1,030,301.
        $this->setAccount($saver, 1000000, 1000000);
        $this->tasks(['interest' => 0.01, 'loan_interest' => 0.01])->igbInterest(3);
        $this->assertSame(['balance' => 1030301, 'loan' => 1030301], array_map('intval', $this->account($saver)));

        // A zero rate leaves accounts alone.
        $this->setAccount($saver, 1000000, 1000000);
        $msg = $this->tasks(['interest' => 0, 'loan_interest' => 0])->igbInterest();
        $this->assertSame(['balance' => 1000000, 'loan' => 1000000], array_map('intval', $this->account($saver)));
        $this->assertContains('Applied interest to 0 bank accounts', $msg);
    }

    public function testInterestTaskReadsTheConfiguredRates(): void
    {
        $saver = $this->makePlayer('Saver2');
        $this->setAccount($saver, 10000000, 10000000);
        (new SchedulerTasks(self::$db, self::$config))->igbInterest();
        $s = IBank::settings(self::$config);
        $this->assertSame(10000000 + (int)round(10000000 * $s['interest']), (int)$this->account($saver)['balance']);
        $this->assertSame(10000000 + (int)round(10000000 * $s['loan_interest']), (int)$this->account($saver)['loan']);
    }

    /** @return array{status: int, body: string, location: ?string} */
    private function web(string $method, string $path, array $form = []): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_COOKIEJAR => self::$jar,
            CURLOPT_COOKIEFILE => self::$jar, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form));
        }
        $raw = (string)curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $size = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $head = substr($raw, 0, $size);
        return ['status' => $status, 'body' => substr($raw, $size), 'location' => preg_match('/^Location:\s*(\S+)/mi', $head, $m) ? $m[1] : null];
    }

    private function csrf(string $path): string
    {
        $r = $this->web('GET', $path);
        preg_match('/name="csrf_token" value="([^"]+)"/', $r['body'], $m);
        $this->assertTrue(isset($m[1]), "csrf token on $path (status {$r['status']})");
        return $m[1];
    }

    private function assertBankPage(array $r, array $contains): void
    {
        $this->assertSame(200, $r['status'], 'bank page status, location ' . ($r['location'] ?? ''));
        foreach (['Fatal error', 'Warning:', 'Notice:', 'Deprecated:', 'Stack trace', 'Uncaught'] as $bad) {
            $this->assertNotContains($bad, $r['body'], 'bank page must not emit PHP errors');
        }
        foreach ($contains as $c) {
            $this->assertContains($c, $r['body'], 'bank page');
        }
    }

    public function testBankPageShowsTheRatesAndEnforcesTheLimit(): void
    {
        $me = $this->makePlayer('Banker', ['sector' => 1]);
        $email = $this->ship($me)['email'];
        $r = $this->web('POST', '/login', ['csrf_token' => $this->csrf('/'), 'email' => $email, 'password' => 'password123']);
        $this->assertSame('/main', $r['location'], 'login');
        // The page refreshes nothing itself, so fix the score it reads.
        $this->db()->execute('UPDATE ships SET score = 1000, turns_used = 1000 WHERE ship_id = :id', ['id' => $me]);   // net worth 1,000,000; transfers need turns played (issue #265)
        $this->setAccount($me, 0, 0);

        $s = IBank::settings(self::$config);
        $pct = static fn(float $r): string => rtrim(rtrim(number_format($r * 100, 4, '.', ''), '0'), '.');
        $page = $this->web('GET', '/ibank');
        $this->assertBankPage($page, [
            'Interest on deposits: <strong>' . $pct($s['interest']) . '%</strong>',
            'Interest on loans: <strong>' . $pct($s['loan_interest']) . '%</strong>',
            'Transfer fee: <strong>' . $pct($s['transfer_fee']) . '%</strong>',
            'Loan origination fee: <strong>' . $pct($s['loan_fee']) . '%</strong>',
            'Maximum loan: <strong>' . $pct($s['loan_limit']) . '%</strong>',
            number_format(IBank::calculateLoanLimit(1000000, $s['loan_limit'])) . ' CR',
        ]);
        $this->assertNotContains('<strong>0%</strong>', $page['body'], 'no blank rates');

        $limit = IBank::calculateLoanLimit(1000000, $s['loan_limit']);
        $this->web('POST', '/ibank/loan', ['csrf_token' => $this->csrf('/ibank'), 'amount' => (string)($limit + 1)]);
        $this->assertSame(0, (int)$this->account($me)['loan'], 'a loan over the limit is refused');
        $this->web('POST', '/ibank/loan', ['csrf_token' => $this->csrf('/ibank'), 'amount' => (string)$limit]);
        $this->assertSame($limit, (int)$this->account($me)['loan']);
        $this->assertSame($limit - (int)round($limit * $s['loan_fee']), (int)$this->account($me)['balance']);
        $this->assertBankPage($this->web('GET', '/ibank'), ['You have reached your maximum loan limit']);

        // Transfers charge the configured fee.
        $friend = $this->makePlayer('Friend');
        $this->setAccount($friend, 0, 0);
        $this->setAccount($me, 100000, $limit);
        $this->web('POST', '/ibank/transfer', ['csrf_token' => $this->csrf('/ibank'), 'recipient' => 'Friend', 'amount' => '10000']);
        $this->assertSame(10000, (int)$this->account($friend)['balance']);
        $this->assertSame(100000 - 10000 - (int)round(10000 * $s['transfer_fee']), (int)$this->account($me)['balance']);
    }

    /** Issue #265: a refused transfer says why on the bank page, each limit in turn. */
    public function testWebTransferRefusalsSayWhy(): void
    {
        $mule = $this->makePlayer('Mule Account', ['sector' => 1, 'turns_used' => 5, 'score' => 100]);
        $main = $this->makePlayer('Main Account');
        $r = $this->web('POST', '/login', ['csrf_token' => $this->csrf('/'), 'email' => $this->ship($mule)['email'], 'password' => 'password123']);
        $this->assertSame('/main', $r['location'], 'login');
        $this->setAccount($mule, 50000, 0);
        $this->setAccount($main, 0, 0);
        $send = fn(int $amount) => $this->web('POST', '/ibank/transfer', ['csrf_token' => $this->csrf('/ibank'), 'recipient' => 'Main Account', 'amount' => (string)$amount]);

        $send(1000);
        $this->assertBankPage($this->web('GET', '/ibank'), ['too new to send transfers', 'at least 100 turns first (you have used 5)']);
        $this->assertSame(50000, (int)$this->account($mule)['balance'], 'nothing moved');

        $this->db()->execute('UPDATE ships SET turns_used = 500, credits = 0 WHERE ship_id = :id', ['id' => $mule]);   // net worth 10,000 + 50,000: 30,000 at most
        $send(40000);
        $this->assertBankPage($this->web('GET', '/ibank'), ['at most 50% of your net worth', '30,000 credits']);
        $this->assertSame(0, (int)$this->account($main)['balance']);

        $send(1000);
        $this->assertSame(1000, (int)$this->account($main)['balance']);
        $this->web('GET', '/ibank');   // shows the success message
        $send(1000);
        $this->assertBankPage($this->web('GET', '/ibank'), ['Please wait 5 more minutes before sending another transfer']);
        $this->assertSame(1000, (int)$this->account($main)['balance']);

        $this->db()->execute('UPDATE igb_transfers SET transfer_time = transfer_time - interval \'10 minutes\'');
        $send(1000);
        $this->assertBankPage($this->web('GET', '/ibank'), ['Please wait 20 more minutes before sending to Main Account again']);
        $this->db()->execute('UPDATE igb_transfers SET transfer_time = transfer_time - interval \'25 minutes\'');
        $send(1000);
        $this->assertSame(2000, (int)$this->account($main)['balance'], 'allowed again after the waits');
    }
}
