<?php
/* Copyright (C) 2025-2026	MDW	<mdeweerd@users.noreply.github.com>
 */

/**
 * \file    class/ExtraitCompte.class.php
 * \brief   Account statement of a third party: data preparation and
 *          statement models.
 */

/**
 * Account statement of a third party.
 *
 * @phpstan-type ExtraitCompteLine array{id:int,date:int,ref:string,due:int,total_ht:float,total_tva:float,total_ttc:float,paid:float,remaining:float,status:string,payments:array<int,array{ref:string,date:string,amount:float}>,credits:array<int,array{ref:string,date:string,amount:float}>}
 * @phan-type ExtraitCompteLine = array{id:int,date:int,ref:string,due:int,total_ht:float,total_tva:float,total_ttc:float,paid:float,remaining:float,status:string,payments:array<int,array{ref:string,date:string,amount:float}>,credits:array<int,array{ref:string,date:string,amount:float}>}
 * @phpstan-type ExtraitCompteData array{client:Societe,start:string,end:string,actual_start:string,actual_end:string,all_dates:bool,opening_balance:float,opening_count:int,opening_events:array<int,array{ts:int,date:string,label:string,amount:float,ref:string}>,lines:array<int,ExtraitCompteLine>,total_ht:float,total_tva:float,total_ttc:float,total_paid:float,total_remaining:float}
 * @phan-type ExtraitCompteData = array{client:Societe,start:string,end:string,actual_start:string,actual_end:string,all_dates:bool,opening_balance:float,opening_count:int,opening_events:array<int,array{ts:int,date:string,label:string,amount:float,ref:string}>,lines:array<int,ExtraitCompteLine>,total_ht:float,total_tva:float,total_ttc:float,total_paid:float,total_remaining:float}
 * @phpstan-type ExtraitCompteMatrix array{columns:array<int,string>,aligns:array<int,string>,weights:array<int,int>,rows:array<int,array<int,string>>,rows_num:array<int,array<int,float>>,row_styles:array<int,string>,total:array<int,string>,total_num:array<int,float>}
 * @phan-type ExtraitCompteMatrix = array{columns:array<int,string>,aligns:array<int,string>,weights:array<int,int>,rows:array<int,array<int,string>>,rows_num:array<int,array<int,float>>,row_styles:array<int,string>,total:array<int,string>,total_num:array<int,float>}
 */
class ExtraitCompte
{
	/**
	 * @var DoliDB Database handler
	 */
	public $db;

	/**
	 * Statement codes, in selection order.
	 */
	public const MODELS = array('classic', 'balanceforward', 'openitem', 'aging', 'debtstatement', 'all');

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Statement models with their translated labels.
	 *
	 * @return array<string,string> Statement code => label
	 */
	public function getModels()
	{
		global $langs;

		$models = array();
		foreach (self::MODELS as $code) {
			$models[$code] = $langs->transnoentities('Model'.ucfirst($code));
		}

		return $models;
	}

	/**
	 * Whether a statement code is known.
	 *
	 * @param string $model Statement code
	 * @return bool True when the code is a known statement
	 */
	public function isKnownModel($model)
	{
		return in_array($model, self::MODELS, true);
	}

	/**
	 * Title of the statement (client, actual period).
	 *
	 * @param ExtraitCompteData $data Prepared statement data
	 * @return string Translated title
	 */
	public function getStatementTitle($data)
	{
		global $langs;

		return $langs->transnoentities("AccountExtractTitle", (string) $data['client']->name, $this->printDay($data['actual_start']), $this->printDay($data['actual_end']));
	}

	/**
	 * Currency of the statement amounts (FR-11): the invoice totals and
	 * the payments are recorded in the main currency of the instance
	 * ($conf->currency), so every model states it once with its label
	 * and its ISO code ("Montants en Euros (EUR)" in the document
	 * language).
	 *
	 * @return string Translated currency mention
	 */
	public function getCurrencyLine()
	{
		global $conf, $langs;

		$code = (string) $conf->currency;
		$langs->load('dict');
		$label = $langs->transnoentities('Currency'.$code);
		if ($label === 'Currency'.$code || $label === '') {
			$label = $code;
		}

		return $langs->transnoentities('AmountsInCurrency', $label, $code);
	}

	/**
	 * Format an amount at the total precision of the instance: the
	 * difference of two equal floats can leave a tiny residue (a paid
	 * invoice at 1e-13), and price() then extends the decimals of the
	 * value instead of rounding the residue away (0,00000000 for a
	 * fully paid invoice instead of 0,00).
	 *
	 * @param mixed $amount Amount to format
	 * @return string Amount formatted at the total precision
	 */
	private function priceTot($amount)
	{
		return price((float) price2num((float) $amount, 'MT'));
	}

	/**
	 * Format a date at the day format. The statement data carries
	 * dates as 'YYYY-MM-DD' strings (the payment dates read from the
	 * database carry 'YYYY-MM-DD HH:MM:SS'); dol_print_date expects a
	 * timestamp and logs a "bad value" warning on a string, so the
	 * value is converted first. Timestamps pass through unchanged.
	 *
	 * @param string|int $date Date value (timestamp or date string)
	 * @return string Formatted date
	 */
	public function printDay($date)
	{
		return dol_print_date(is_numeric($date) ? (int) $date : (int) strtotime((string) $date), 'day');
	}

	/**
	 * Prepare the account statement data of a client. Draft invoices
	 * are excluded (FR-12): they appear in no model and never trigger
	 * the backtrack rule.
	 *
	 * @param int $client_id Thirdparty id
	 * @param string|null $start_date Start date filter (YYYY-MM-DD)
	 * @param string|bool $all_dates "1" or true to show all dates
	 * @param string $model Statement code (the backtrack rule does not
	 *                     apply to balanceforward, which carries the
	 *                     older unpaid as its opening balance instead)
	 * @return ExtraitCompteData|false Data of the statement, false when the thirdparty cannot be fetched
	 */
	public function prepareExtraitCompte($client_id, $start_date = null, $all_dates = false, $model = 'classic')
	{
		global $langs;

		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
		require_once DOL_DOCUMENT_ROOT.'/societe/class/client.class.php';
		require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';

		// Load translation files required by the page
		$langs->loadLangs(array("companies", "bills", "payments"));

		// Fetch client information
		$client = new Societe($this->db);
		if ($client->fetch($client_id) < 0) {
			setEventMessages($client->error, $client->errors, 'errors');
			return false;
		}

		// If "All" button was clicked, use a very early date
		if ($all_dates) {
			$start_date = '1900-01-01';
		} elseif ($start_date === null || empty($start_date)) {
			// Calculate default start date (first day of previous trimester) if not provided
			$start_date = $this->getFirstDayOfPreviousTrimester();
		} else {
			// Ensure date is in YYYY-MM-DD format (HTML5 date input already provides this)
			$start_date = preg_replace('/[^0-9\-]/', '', $start_date);
			if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start_date)) {
				$start_date = $this->getFirstDayOfPreviousTrimester();
			}
		}

		// Get all invoices for the client
		$facture_static = new Facture($this->db);
		$all_invoices = $facture_static->liste_array(0, 0, null, $client_id);

		if (!is_array($all_invoices)) {
			setEventMessages($facture_static->error, $facture_static->errors, 'errors');
			return false;
		}

		// Apply backtrack rule: if there's an unpaid invoice older than
		// start_date, adjust start_date - except for the balanceforward
		// model, which keeps the requested start date and carries the
		// older unpaid as its opening balance.
		if ($model != 'balanceforward') {
			$earliest_unpaid_date = $this->findEarliestUnpaidInvoiceDate($all_invoices);
			// $earliest_unpaid_date is a timestamp, $start_date is a string in YYYY-MM-DD format
			if ($earliest_unpaid_date && $start_date && $earliest_unpaid_date < strtotime($start_date)) {
				$start_date = dol_print_date($earliest_unpaid_date, '%Y-%m-%d');
			}
		}

		$end_date = date('Y-m-d');

		$lines = array();
		$opening_balance = 0.0;
		$opening_count = 0;
		$opening_events = array();
		$total_ht = 0.0;
		$total_tva = 0.0;
		$total_ttc = 0.0;
		$total_paid = 0.0;
		$total_remaining = 0.0;
		$actual_start = null;
		$actual_end = null;

		foreach ($all_invoices as $invoice) {
			$invoiceObj = new Facture($this->db);
			if ($invoiceObj->fetch($invoice['id']) < 0) {
				setEventMessages($invoiceObj->error, $invoiceObj->errors, 'errors');
				continue;
			}

			// Draft documents have no place in a statement (FR-12)
			if ((int) $invoiceObj->status === Facture::STATUS_DRAFT) {
				continue;
			}

			// Normalize date for comparison (handle both string and timestamp)
			$invoice_date_str = is_numeric($invoiceObj->date) ? date('Y-m-d', (int) $invoiceObj->date) : (string) $invoiceObj->date;
			$in_period = $invoice_date_str >= $start_date;

			// Fetch payments for the invoice
			$payments = $invoiceObj->getListOfPayments();

			if (!is_array($payments)) {
				setEventMessages($invoiceObj->error, $invoiceObj->errors, 'errors');
				continue;
			}

			// Calculate paid amounts
			$paid = 0.0;
			$payment_list = array();
			foreach ($payments as $payment) {
				$amount = (float) $payment['amount'];
				$paid += $amount;
				$payment_list[] = array('ref' => (string) $payment['ref'], 'date' => (string) $payment['date'], 'amount' => $amount);
			}

			// Retrieve credit notes of the invoice
			$creditnotes = $this->getCreditNotesFromInvoice((int) $invoice['id']);

			if (!is_array($creditnotes)) {
				setEventMessages($this->db->error(), null, 'errors');
				continue;
			}

			$credit_list = array();
			foreach ($creditnotes as $creditnote) {
				$destInvoice = new Facture($this->db);
				if ($destInvoice->fetch($creditnote['invoice_used_id']) < 0) {
					setEventMessages($destInvoice->error, $destInvoice->errors, 'errors');
					continue;
				}
				$amount = (float) $creditnote['amount_ttc'];
				$credit_list[] = array('ref' => (string) $destInvoice->ref, 'date' => (string) $creditnote['date'], 'amount' => $amount);
				$paid -= $amount;
			}

			// Calculate remaining amount due
			$remaining = (float) $invoiceObj->total_ttc - $paid;

			if ($in_period) {
				$lines[] = array(
					'id' => (int) $invoice['id'],
					'date' => (int) $invoiceObj->date,
					'ref' => (string) $invoiceObj->ref,
					'due' => (int) ($invoiceObj->date_lim_reglement ?: $invoiceObj->date),
					'total_ht' => (float) $invoiceObj->total_ht,
					'total_tva' => (float) $invoiceObj->total_tva,
					'total_ttc' => (float) $invoiceObj->total_ttc,
					'paid' => $paid,
					'remaining' => $remaining,
					'status' => $invoiceObj->getLibStatut(1, $paid),
					'payments' => $payment_list,
					'credits' => $credit_list
				);

				$total_ht += (float) $invoiceObj->total_ht;
				$total_tva += (float) $invoiceObj->total_tva;
				$total_ttc += (float) $invoiceObj->total_ttc;
				$total_paid += $paid;
				$total_remaining += $remaining;

				if ($actual_start === null || $invoice_date_str < $actual_start) {
					$actual_start = $invoice_date_str;
				}
				if ($actual_end === null || $invoice_date_str > $actual_end) {
					$actual_end = $invoice_date_str;
				}
			} else {
				// An abandoned invoice is not due anymore: the backtrack
				// rule (findEarliestUnpaidInvoiceDate) skips it when it
				// decides the start date of the other models, so the
				// running balance skips it too. Its remaining at the
				// start date feeds no opening balance, and the payments
				// it may still receive in the period are no movements:
				// the debt they reduce was never counted. Counting them
				// left the closing balance higher than the total due of
				// the classic, openitem and aging models by the
				// abandoned part.
				if ($invoiceObj->status == Facture::STATUS_ABANDONED) {
					continue;
				}
				// Before the start date: the part still unpaid at the start
				// date feeds the opening balance of the balanceforward
				// model, and the payments these older invoices receive in
				// the period feed its movements. The balance at the start
				// date must not count the payments of the period: they
				// come back as movements.
				$paid_before_start = 0.0;
				foreach ($payment_list as $payment) {
					if ((string) $payment['date'] < $start_date) {
						$paid_before_start += (float) $payment['amount'];
					}
				}
				foreach ($credit_list as $credit) {
					if (substr((string) $credit['date'], 0, 10) < $start_date) {
						$paid_before_start -= (float) $credit['amount'];
					}
				}
				$remaining_at_start = (float) $invoiceObj->total_ttc - $paid_before_start;
				if ($remaining_at_start > 0.001) {
					$opening_balance += $remaining_at_start;
					$opening_count++;
				}
				// A discount consumed on one of these older invoices
				// appears as a payment line of the target invoice (Dolibarr
				// lists the consumed discounts as payments), so the older
				// credit notes add no movement of their own.
				foreach ($payment_list as $payment) {
					if ((string) $payment['date'] >= $start_date) {
						$opening_events[] = array(
							'ts' => (int) strtotime((string) $payment['date']),
							'date' => $this->printDay($payment['date']),
							'label' => $langs->transnoentities('PaymentMovement', (string) $payment['ref']),
							'amount' => -(float) $payment['amount'],
							'ref' => (string) $payment['ref']
						);
					}
				}
			}
		}

		// If no invoice found, use filter dates
		if ($actual_start === null) {
			$actual_start = (string) $start_date;
		}
		if ($actual_end === null) {
			$actual_end = $end_date;
		}

		return array(
			'client' => $client,
			'start' => (string) $start_date,
			'end' => $end_date,
			'actual_start' => $actual_start,
			'actual_end' => $actual_end,
			'all_dates' => (bool) $all_dates,
			'opening_balance' => $opening_balance,
			'opening_count' => $opening_count,
			'opening_events' => $opening_events,
			'lines' => $lines,
			'total_ht' => $total_ht,
			'total_tva' => $total_tva,
			'total_ttc' => $total_ttc,
			'total_paid' => $total_paid,
			'total_remaining' => $total_remaining
		);
	}

	/**
	 * Display the account extract for a client.
	 *
	 * @param int $client_id Thirdparty id
	 * @param string|null $start_date Start date filter (YYYY-MM-DD)
	 * @param string|bool $all_dates "1" or true to show all dates
	 * @param string $model Statement code ('all' displays every model one after another)
	 * @return void
	 */
	public function displayExtraitCompte($client_id, $start_date = null, $all_dates = false, $model = 'classic')
	{
		global $langs;

		$data = $this->prepareExtraitCompte($client_id, $start_date, $all_dates, $model);
		if ($data === false) {
			return;
		}

		print '<div id="extraitcompte-tab-content">';
		print '<h1>' . $this->getStatementTitle($data) . '</h1>';
		print '<div class="opacitymedium">' . $this->getCurrencyLine() . '</div>';

		$models = $model == 'all' ? array('classic', 'balanceforward', 'openitem', 'aging', 'debtstatement') : array($model);
		foreach ($models as $one_model) {
			print '<h2>' . $langs->transnoentities('Model'.ucfirst($one_model)) . '</h2>';
			if ($one_model == 'classic') {
				$this->renderClassicHtml($data);
			} else {
				$this->renderMatrixHtml($this->getTableMatrix($data, $one_model));
			}
		}

		print '</div>';
	}

	/**
	 * Table matrix of one statement model: column labels, alignments,
	 * relative widths, formatted cell rows and the total row. The shape
	 * shared by the exports (PDF, XLSX) and the non-classic displays.
	 *
	 * @param ExtraitCompteData $data Prepared statement data
	 * @param string $model Statement code, never 'all'
	 * @return ExtraitCompteMatrix
	 */
	public function getTableMatrix($data, $model)
	{
		global $langs;

		// Initialized up front: the analysers cannot prove that the
		// switch below assigns them on every path.
		$columns = array();
		$aligns = array();
		$weights = array();
		$rows = array();
		// Raw amounts of each row (column index => value) and of the
		// total row: the display strings of $rows/$total are formatted
		// for the PDF and the screen, the XLSX export needs the numbers
		// to write numeric cells and to build its formulas on.
		$rows_num = array();
		$row_styles = array();
		$total = array();
		$total_num = array();

		switch ($model) {
			case 'balanceforward':
				$columns = array($langs->transnoentities('ColDate'), $langs->transnoentities('ColLabel'), $langs->transnoentities('ColDebit'), $langs->transnoentities('ColCredit'), $langs->transnoentities('ColBalance'));
				$aligns = array('L', 'L', 'R', 'R', 'R');
				$weights = array(22, 74, 26, 26, 26);
				$rows = array();

				// Opening balance at the start date, carried in the
				// debit or credit column as the case may be, so that
				// debit - credit = balance holds on this first line
				// too. The line is italic to tell it apart from the
				// movements of the period.
				$balance = $data['opening_balance'];
				$opening_debit = 0.0;
				$opening_credit = 0.0;
				if ($balance > 0.001) {
					$opening_debit = $balance;
				} elseif ($balance < -0.001) {
					$opening_credit = -$balance;
				}
				$row_styles = array(0 => 'I');
				$rows[] = array(
					$this->printDay($data['start']),
					$langs->transnoentities('OpeningBalance', $this->printDay($data['start'])),
					$opening_debit > 0.0 ? $this->priceTot($opening_debit) : '',
					$opening_credit > 0.0 ? $this->priceTot($opening_credit) : '',
					$this->priceTot($balance)
				);
				$opening_amounts = array();
				if ($opening_debit > 0.0) {
					$opening_amounts[2] = $opening_debit;
				}
				if ($opening_credit > 0.0) {
					$opening_amounts[3] = $opening_credit;
				}
				$rows_num[] = $opening_amounts;

				// Movements of the period: the invoices of the period with
				// their payments, plus the payments the older invoices
				// receive in the period. A credit note is carried by its
				// own invoice row, and the discount it consumes appears
				// once, as the payment line of the target invoice: the
				// discount lines of the period (their reference is the
				// credit note of the period) are already carried by that
				// credit note row, and the credit notes of the period add
				// no movement of their own.
				$refs = array();
				foreach ($data['lines'] as $line) {
					$refs[$line['ref']] = true;
				}
				$events = array();
				// One movement line per payment: getListOfPayments() lists
				// a payment once per invoice it settles (one
				// paiement_facture row per allocation), so a payment
				// split over several invoices would otherwise appear as
				// several lines. The single line carries the sum of the
				// allocations of the payment, keeping the running
				// balance exact.
				$payments_by_ref = array();
				foreach ($data['lines'] as $line) {
					$events[] = array(
						'ts' => $line['date'],
						'date' => dol_print_date($line['date'], 'day'),
						'label' => $langs->transnoentities('InvoiceMovement', $line['ref']),
						'amount' => $line['total_ttc']
					);
					foreach ($line['payments'] as $payment) {
						if (isset($refs[$payment['ref']])) {
							// Discount of a credit note of the period: the
							// credit note row already carries its amount.
							continue;
						}
						$ref = (string) $payment['ref'];
						if (!isset($payments_by_ref[$ref])) {
							$payments_by_ref[$ref] = array(
								'ts' => (int) strtotime((string) $payment['date']),
								'date' => $this->printDay($payment['date']),
								'label' => $langs->transnoentities('PaymentMovement', $ref),
								'amount' => 0.0
							);
						}
						$payments_by_ref[$ref]['amount'] -= (float) $payment['amount'];
					}
				}
				foreach ($data['opening_events'] as $event) {
					if (isset($event['ref'], $refs[$event['ref']])) {
						// Same rule for the older invoices paid in the period
						// with a credit note of the period.
						continue;
					}
					$ref = (string) $event['ref'];
					if (!isset($payments_by_ref[$ref])) {
						$payments_by_ref[$ref] = $event;
					} else {
						// The same payment also settles an invoice of the
						// period: one line for the payment, both parts.
						$payments_by_ref[$ref]['amount'] += (float) $event['amount'];
					}
				}
				foreach ($payments_by_ref as $payment_event) {
					$events[] = $payment_event;
				}

				// Chronological: same-day events keep their insertion order
				$sorted = array();
				foreach ($events as $event) {
					$sorted[$event['ts']][] = $event;
				}
				ksort($sorted);

				// The totals carry the opening balance too, so the
				// total row satisfies debit - credit = closing balance
				$debit = $opening_debit;
				$credit = $opening_credit;
				foreach ($sorted as $same_day) {
					foreach ($same_day as $event) {
						$balance += $event['amount'];
						if ($event['amount'] >= 0.0) {
							$debit += $event['amount'];
							$rows[] = array($event['date'], $event['label'], $this->priceTot($event['amount']), '', $this->priceTot($balance));
							$rows_num[] = array(2 => $event['amount']);
						} else {
							$credit += -$event['amount'];
							$rows[] = array($event['date'], $event['label'], '', $this->priceTot(-$event['amount']), $this->priceTot($balance));
							$rows_num[] = array(3 => -$event['amount']);
						}
					}
				}

				$total = array($langs->transnoentities('ClosingBalance'), '', $this->priceTot($debit), $this->priceTot($credit), $this->priceTot($balance));
				$total_num = array(2 => $debit, 3 => $credit, 4 => $balance);
				break;
			case 'openitem':
				$columns = array($langs->transnoentities('ColDate'), $langs->transnoentities('ColReference'), $langs->transnoentities('ColDueDate'), $langs->transnoentities('ColAmountTTC'), $langs->transnoentities('ColAmountPaid'), $langs->transnoentities('ColAmountRemaining'), $langs->transnoentities('ColDaysLate'));
				$aligns = array('L', 'L', 'L', 'R', 'R', 'R', 'R');
				$weights = array(22, 30, 22, 27, 27, 32, 30);
				$rows = array();
				$total_remaining = 0.0;
				$today = time();
				foreach ($data['lines'] as $line) {
					if ($line['remaining'] <= 0.001) {
						continue;
					}
					$total_remaining += $line['remaining'];
					$days_late = 0;
					if ($line['due'] < $today) {
						$days_late = (int) floor(($today - $line['due']) / 86400);
					}
					$rows[] = array(
						dol_print_date($line['date'], 'day'),
						$line['ref'],
						dol_print_date($line['due'], 'day'),
						$this->priceTot($line['total_ttc']),
						$this->priceTot($line['paid']),
						$this->priceTot($line['remaining']),
						$days_late > 0 ? (string) $days_late : '-'
					);
					$row_amounts = array(3 => (float) $line['total_ttc'], 4 => (float) $line['paid']);
					if ($days_late > 0) {
						$row_amounts[6] = $days_late;
					}
					$rows_num[] = $row_amounts;
				}
				$total = array($langs->transnoentities('ColTotalDue'), '', '', '', '', $this->priceTot($total_remaining), '');
				$total_num = array(5 => $total_remaining);
				break;
			case 'aging':
				$columns = array($langs->transnoentities('ColReference'), $langs->transnoentities('ColDueDate'), $langs->transnoentities('ColNotDue'), $langs->transnoentities('ColDays1to30'), $langs->transnoentities('ColDays31to60'), $langs->transnoentities('ColDays61to90'), $langs->transnoentities('ColDaysOver90'), $langs->transnoentities('ColTotalDue'));
				$aligns = array('L', 'L', 'R', 'R', 'R', 'R', 'R', 'R');
				$weights = array(26, 20, 20, 16, 16, 16, 16, 22);
				$rows = array();
				$today = time();
				$sums = array(0.0, 0.0, 0.0, 0.0, 0.0);
				foreach ($data['lines'] as $line) {
					if ($line['remaining'] <= 0.001) {
						continue;
					}
					$days = (int) floor(($today - $line['due']) / 86400);
					if ($days < 1) {
						$bucket = 0;
					} elseif ($days <= 30) {
						$bucket = 1;
					} elseif ($days <= 60) {
						$bucket = 2;
					} elseif ($days <= 90) {
						$bucket = 3;
					} else {
						$bucket = 4;
					}
					$sums[$bucket] += $line['remaining'];
					$cells = array($line['ref'], dol_print_date($line['due'], 'day'), '', '', '', '', '', '');
					$cells[2 + $bucket] = $this->priceTot($line['remaining']);
					$rows[] = $cells;
					$rows_num[] = array(2 + $bucket => (float) $line['remaining']);
				}
				$total = array($langs->transnoentities('RowTotal'), '', $this->priceTot($sums[0]), $this->priceTot($sums[1]), $this->priceTot($sums[2]), $this->priceTot($sums[3]), $this->priceTot($sums[4]), $this->priceTot($sums[0] + $sums[1] + $sums[2] + $sums[3] + $sums[4]));
				$total_num = array(2 => $sums[0], 3 => $sums[1], 4 => $sums[2], 5 => $sums[3], 6 => $sums[4], 7 => array_sum($sums));
				break;
			case 'debtstatement':
				// État de dettes (FR-14), the format French courts ask a
				// creditor to produce to prove a debt (injonction de payer,
				// déclaration de créance): every document of the period
				// with its date, reference, due date, TTC amount, what was
				// paid on it and what remains, then the solde dû. Paid
				// documents stay listed: the court reads the whole
				// account, not only the open items.
				$columns = array($langs->transnoentities('ColDate'), $langs->transnoentities('ColReference'), $langs->transnoentities('ColDueDate'), $langs->transnoentities('ColAmountTTC'), $langs->transnoentities('ColAmountPaid'), $langs->transnoentities('ColAmountRemaining'));
				$aligns = array('L', 'L', 'L', 'R', 'R', 'R');
				$weights = array(24, 34, 24, 30, 30, 32);
				$rows = array();
				foreach (array_reverse($data['lines']) as $line) {
					$rows[] = array(
						dol_print_date($line['date'], 'day'),
						$line['ref'],
						dol_print_date($line['due'], 'day'),
						$this->priceTot($line['total_ttc']),
						$this->priceTot($line['paid']),
						$this->priceTot($line['remaining'])
					);
					$rows_num[] = array(3 => (float) $line['total_ttc'], 4 => (float) $line['paid']);
				}
				$total = array($langs->transnoentities('ColTotalDue'), '', '', $this->priceTot($data['total_ttc']), $this->priceTot($data['total_paid']), $this->priceTot($data['total_remaining']));
				$total_num = array(3 => (float) $data['total_ttc'], 4 => (float) $data['total_paid'], 5 => (float) $data['total_remaining']);
				break;
			default:
				// classic: per-invoice detail, the historical view
				$columns = array($langs->transnoentities('ColDate'), $langs->transnoentities('ColReference'), $langs->transnoentities('ColAmountHT'), $langs->transnoentities('ColAmountTVA'), $langs->transnoentities('ColAmountTTC'), $langs->transnoentities('ColAmountPaid'), $langs->transnoentities('ColAmountRemaining'), $langs->transnoentities('ColStatus'), $langs->transnoentities('ColPayments'));
				$aligns = array('L', 'L', 'R', 'R', 'R', 'R', 'R', 'L', 'L');
				// Date +15% and Reference +10% of relative width (the
				// weights drive the PDF column widths): the date and the
				// reference need one character more in the PDF.
				$weights = array(17, 19, 17, 19, 18, 19, 19, 12, 54);
				$rows = array();
				foreach (array_reverse($data['lines']) as $line) {
					$payment_cells = array();
					foreach ($line['payments'] as $payment) {
						$payment_cells[] = $payment['ref'].' - '.$this->printDay($payment['date']).' - '.$this->priceTot($payment['amount']);
					}
					foreach ($line['credits'] as $credit) {
						$payment_cells[] = $credit['ref'].' - '.$this->printDay($credit['date']).' - '.$this->priceTot(-$credit['amount']);
					}
					$rows[] = array(
						dol_print_date($line['date'], 'day'),
						$line['ref'],
						$this->priceTot($line['total_ht']),
						$this->priceTot($line['total_tva']),
						$this->priceTot($line['total_ttc']),
						$this->priceTot($line['paid']),
						$this->priceTot($line['remaining']),
						strip_tags($line['status']),
						$payment_cells ? implode("\n", $payment_cells) : $langs->transnoentities('NoPayments')
					);
					$rows_num[] = array(2 => (float) $line['total_ht'], 3 => (float) $line['total_tva'], 5 => (float) $line['paid']);
				}
				$total = array($langs->transnoentities('RowTotal'), '', $this->priceTot($data['total_ht']), $this->priceTot($data['total_tva']), $this->priceTot($data['total_ttc']), $this->priceTot($data['total_paid']), $this->priceTot($data['total_remaining']), '', '');
				$total_num = array(2 => (float) $data['total_ht'], 3 => (float) $data['total_tva'], 4 => (float) $data['total_ttc'], 5 => (float) $data['total_paid'], 6 => (float) $data['total_remaining']);
				break;
		}

		return array(
			'columns' => $columns,
			'aligns' => $aligns,
			'weights' => $weights,
			'rows' => $rows,
			'rows_num' => $rows_num,
			'row_styles' => $row_styles,
			'total' => $total,
			'total_num' => $total_num
		);
	}

	/**
	 * Display the classic statement table: per-invoice detail with the
	 * payments under each invoice, and the total row of the matrix
	 * (FR-2), so the page shows the same totals as the PDF and XLSX
	 * exports.
	 *
	 * @param ExtraitCompteData $data Prepared statement data
	 * @return void
	 */
	private function renderClassicHtml($data)
	{
		global $langs;

		print '<table class="noborder" width="100%">';
		print '<tr class="liste_titre">';
		print '<td>'.$langs->transnoentities('ColDate').'</td>';
		print '<td>'.$langs->transnoentities('ColReference').'</td>';
		print '<td>'.$langs->transnoentities('ColAmountHT').'</td>';
		print '<td>'.$langs->transnoentities('ColAmountTVA').'</td>';
		print '<td>'.$langs->transnoentities('ColAmountTTC').'</td>';
		print '<td>'.$langs->transnoentities('ColAmountPaid').'</td>';
		print '<td>'.$langs->transnoentities('ColAmountRemaining').'</td>';
		print '<td>'.$langs->transnoentities('ColStatus').'</td>';
		print '<td>'.$langs->transnoentities('ColPayments').'</td>';
		print '</tr>';

		foreach (array_reverse($data['lines']) as $line) {
			// Payments and credit notes under the invoice
			$infoPaiement = '';
			foreach ($line['payments'] as $payment) {
				$infoPaiement .= '<div>'. $payment['ref'] ." - <b>".$this->printDay($payment['date']) . '</b> - '.$this->priceTot($payment['amount']).'</div>';
			}
			foreach ($line['credits'] as $credit) {
				$infoPaiement .= '<div>'. $credit['ref'] ." - <b>".$this->printDay($credit['date']) . '</b> - '.$this->priceTot(-$credit['amount']).'</div>';
			}

			print '<tr>';
			print '<td>' . dol_print_date($line['date'], 'day') . '</td>';
			print '<td>' . $line['ref'] . '</td>';
			print '<td>' . $this->priceTot($line['total_ht']) . '</td>';
			print '<td>' . $this->priceTot($line['total_tva']) . '</td>';
			print '<td>' . $this->priceTot($line['total_ttc']) . '</td>';
			print '<td>' . $this->priceTot($line['paid']) . '</td>';
			print '<td>' . $this->priceTot($line['remaining']) . '</td>';
			print '<td>' . $line['status'] . '</td>';
			print '<td>';
			print $infoPaiement === '' ? $langs->transnoentities('NoPayments') : $infoPaiement;
			print '</td>';
			print '</tr>';
		}

		// Total row: the cells of the classic matrix total, so the page
		// carries the same totals (HT, TVA, TTC, paid, remaining due)
		// as the PDF and XLSX exports
		$matrix = $this->getTableMatrix($data, 'classic');
		print '<tr class="liste_total">';
		foreach ($matrix['total'] as $i => $cell) {
			print '<td'.($matrix['aligns'][$i] == 'R' ? ' class="right"' : '').'>'.dol_escape_htmltag($cell).'</td>';
		}
		print '</tr>';

		print '</table>';
	}

	/**
	 * Display a matrix statement model as a table.
	 *
	 * @param ExtraitCompteMatrix $matrix Table matrix of the model
	 * @return void
	 */
	private function renderMatrixHtml($matrix)
	{
		$col_count = count($matrix['columns']);

		print '<table class="noborder" width="100%">';
		print '<tr class="liste_titre">';
		for ($i = 0; $i < $col_count; $i++) {
			print '<td'.($matrix['aligns'][$i] == 'R' ? ' class="right"' : '').'>'.dol_escape_htmltag($matrix['columns'][$i]).'</td>';
		}
		print '</tr>';

		foreach ($matrix['rows'] as $row_index => $row) {
			// Row style (italic opening line): inline, so it needs no
			// module stylesheet; the font code is the TCPDF one.
			$style = '';
			if (isset($matrix['row_styles'][$row_index])) {
				if ($matrix['row_styles'][$row_index] === 'I') {
					$style = 'font-style:italic;';
				} elseif ($matrix['row_styles'][$row_index] === 'B') {
					$style = 'font-weight:bold;';
				}
			}
			print '<tr class="oddeven"'.($style !== '' ? ' style="'.$style.'"' : '').'>';
			for ($i = 0; $i < $col_count; $i++) {
				print '<td'.($matrix['aligns'][$i] == 'R' ? ' class="right"' : '').'>'.dol_escape_htmltag($row[$i]).'</td>';
			}
			print '</tr>';
		}

		print '<tr class="liste_total">';
		for ($i = 0; $i < $col_count; $i++) {
			print '<td'.($matrix['aligns'][$i] == 'R' ? ' class="right"' : '').'>'.dol_escape_htmltag($matrix['total'][$i]).'</td>';
		}
		print '</tr>';

		print '</table>';
	}

	/**
	 * Get credit notes linked to an invoice
	 *
	 * @param int $id Invoice rowid
	 * @return array<int,array{date:string,invoice_used_id:int,invoice_src_id:int,amount_ttc:float}>|false
	 */
	private function getCreditNotesFromInvoice($id)
	{
		$result = array();

		$sql = "SELECT rowid, datec, fk_facture, fk_facture_source, amount_ttc";
		$sql .= " FROM ".$this->db->prefix().'societe_remise_except';
		$sql .= " WHERE fk_facture_source = ".((int) $id);
		$resql = $this->db->query($sql);

		if (!$resql) {
			setEventMessages($this->db->error(), null, 'errors');
			return false;
		}

		$num = $this->db->num_rows($resql);
		$i = 0;
		while ($i < $num) {
			$row = $this->db->fetch_row($resql);
			if (!is_array($row)) {
				$i++;
				continue;
			}
			$item = array(
				'date' => (string) $row[1],
				'invoice_used_id' => (int) $row[2],
				'invoice_src_id' => (int) $row[3],
				'amount_ttc' => (float) $row[4]
			);
			$result[] = $item;
			$i++;
		}

		return $result;
	}

	/**
	 * Get the first day of the previous trimester
	 *
	 * @return string Date in YYYY-MM-DD format
	 */
	private function getFirstDayOfPreviousTrimester()
	{
		$current_month = (int)date('n');
		$current_year = (int)date('Y');

		// Determine current trimester (1-3, 4-6, 7-9, 10-12)
		$current_trimester = (int)ceil($current_month / 3);

		// Previous trimester
		if ($current_trimester == 1) {
			$prev_trimester = 4;
			$year = $current_year - 1;
		} else {
			$prev_trimester = $current_trimester - 1;
			$year = $current_year;
		}

		// Calculate first month of previous trimester
		$first_month = (($prev_trimester - 1) * 3) + 1;

		// Return first day of that month
		return sprintf('%04d-%02d-01', $year, $first_month);
	}

	/**
	 * Find the earliest unpaid invoice date that is incomplete and not abandoned
	 *
	 * @param array<int,array{id:int}> $invoices Array of invoice entries from liste_array
	 * @return int|null Earliest date timestamp, or null if no such invoice
	 */
	private function findEarliestUnpaidInvoiceDate(array $invoices)
	{
		$earliest_date = null;

		foreach ($invoices as $invoice_entry) {
			$invoiceObj = new Facture($this->db);
			if ($invoiceObj->fetch($invoice_entry['id']) < 0) {
				continue;
			}

			// Check if invoice is unpaid and not abandoned. Use the
			// core remain to pay: getSommePaiement alone counts only
			// the payment table and misses the credit notes, deposits
			// and discounts consumed on the invoice, so an old invoice
			// settled by an avoir would still look unpaid here and
			// wrongly backtrack the start date.
			$remaining = (float) $invoiceObj->getRemainToPay();

			// In Dolibarr, status values:
			// 0 = Draft, 1 = Validated, 2 = Paid (closed), 3 = Cancelled
			// We want invoices that are neither draft (FR-12) nor
			// cancelled and not fully paid
			$status = $invoiceObj->status;

			if ($status != Facture::STATUS_DRAFT && $status != Facture::STATUS_ABANDONED && $remaining > 0) {
				if ($earliest_date === null || $invoiceObj->date < $earliest_date) {
					$earliest_date = $invoiceObj->date;
				}
			}
		}

		return $earliest_date;
	}
}
