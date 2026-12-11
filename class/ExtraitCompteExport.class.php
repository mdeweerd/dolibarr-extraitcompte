<?php
/* Copyright (C) 2025-2026	MDW	<mdeweerd@users.noreply.github.com>
 */

/**
 * \file    class/ExtraitCompteExport.class.php
 * \brief   PDF and XLSX exports of the account statement, built on the
 *          document structures of the Dolibarr core: TCPDF through
 *          pdf_getInstance (like the core PDF document templates) and
 *          PhpSpreadsheet (like the core Excel export driver).
 */

require_once DOL_DOCUMENT_ROOT.'/core/lib/pdf.lib.php';
require_once __DIR__.'/ExtraitCompte.class.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * PDF and XLSX exports of the account statement.
 *
 * @phpstan-type ExtraitCompteData array{client:Societe,start:string,end:string,actual_start:string,actual_end:string,all_dates:bool,opening_balance:float,opening_count:int,opening_events:array<int,array{ts:int,date:string,label:string,amount:float,ref:string}>,lines:array<int,array{id:int,date:int,ref:string,due:int,total_ht:float,total_tva:float,total_ttc:float,paid:float,remaining:float,status:string,payments:array<int,array{ref:string,date:string,amount:float}>,credits:array<int,array{ref:string,date:string,amount:float}>}>,total_ht:float,total_tva:float,total_ttc:float,total_paid:float,total_remaining:float}
 * @phan-type ExtraitCompteData = array{client:Societe,start:string,end:string,actual_start:string,actual_end:string,all_dates:bool,opening_balance:float,opening_count:int,opening_events:array<int,array{ts:int,date:string,label:string,amount:float,ref:string}>,lines:array<int,array{id:int,date:int,ref:string,due:int,total_ht:float,total_tva:float,total_ttc:float,paid:float,remaining:float,status:string,payments:array<int,array{ref:string,date:string,amount:float}>,credits:array<int,array{ref:string,date:string,amount:float}>}>,total_ht:float,total_tva:float,total_ttc:float,total_paid:float,total_remaining:float}
 * @phpstan-type ExtraitCompteMatrix array{columns:array<int,string>,aligns:array<int,string>,weights:array<int,int>,rows:array<int,array<int,string>>,row_styles:array<int,string>,total:array<int,string>}
 * @phan-type ExtraitCompteMatrix = array{columns:array<int,string>,aligns:array<int,string>,weights:array<int,int>,rows:array<int,array<int,string>>,row_styles:array<int,string>,total:array<int,string>}
 */
class ExtraitCompteExport
{
	/**
	 * @var DoliDB Database handler
	 */
	public $db;

	/**
	 * @var float Page width (mm)
	 */
	public $page_largeur;

	/**
	 * @var float Page height (mm)
	 */
	public $page_hauteur;

	/**
	 * @var float Left margin (mm)
	 */
	public $marge_gauche = 10.0;

	/**
	 * @var float Right margin (mm)
	 */
	public $marge_droite = 10.0;

	/**
	 * @var float Top margin (mm)
	 */
	public $marge_haute = 10.0;

	/**
	 * @var float Bottom margin (mm)
	 */
	public $marge_basse = 10.0;

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;

		$formatarray = pdf_getFormat();
		$this->page_largeur = (float) $formatarray['width'];
		$this->page_hauteur = (float) $formatarray['height'];
	}

	/**
	 * Statement codes to export: the given code, or every model for 'all'.
	 *
	 * @param string $model Statement code
	 * @return array<int,string> Statement codes
	 */
	private function exportModels($model)
	{
		if ($model == 'all') {
			return array('classic', 'balanceforward', 'openitem', 'aging', 'debtstatement');
		}

		return array($model);
	}

	/**
	 * Base name of an export file, without extension.
	 *
	 * @param ExtraitCompteData $data Prepared statement data
	 * @param string $model Statement code
	 * @return string Sanitized base name
	 */
	private function exportBasename($data, $model)
	{
		global $langs;

		return dol_sanitizeFileName(dol_sanitizeFileName($langs->transnoentities('ExtraitCompte')).'_'.dol_sanitizeFileName((string) $data['client']->name).'_'.$model.'_'.date('Y-m-d'));
	}

	/**
	 * Export file name of a statement.
	 *
	 * @param ExtraitCompteData $data Prepared statement data
	 * @param string $model Statement code
	 * @param string $extension File extension (pdf, xlsx)
	 * @return string Sanitized file name
	 */
	private function exportFilename($data, $model, $extension)
	{
		return $this->exportBasename($data, $model).'.'.$extension;
	}

	/**
	 * Stream the statement as a PDF (FR-9), following the core document
	 * templates: pdf_getInstance, page head with logo or emitter and the
	 * client, table with the column header repeated on every page, and
	 * the core footer (free text EXTRAITCOMPTE_FREE_TEXT). Every page
	 * head carries the mention that the statement is issued under all
	 * reserves. 'all' streams every model, one per page.
	 *
	 * @param ExtraitCompteData $data Prepared statement data
	 * @param string $model Statement code ('all' = every model, one per page)
	 * @return void
	 */
	public function streamPdf($data, $model)
	{
		$pdf = $this->buildPdf($data, $model);

		$filename = $this->exportFilename($data, $model, 'pdf');

		$pdf->Output($filename, 'D');
	}

	/**
	 * Build the PDF of the statement, following the core document
	 * templates: pdf_getInstance, page head with logo or emitter and
	 * the client, table with the column header repeated on every page,
	 * and the core footer (free text EXTRAITCOMPTE_FREE_TEXT). Every
	 * page head carries the mention that the statement is issued under
	 * all reserves. 'all' builds every model, one per page.
	 *
	 * @param ExtraitCompteData $data Prepared statement data
	 * @param string $model Statement code ('all' = every model, one per page)
	 * @return TCPDF The built document
	 */
	private function buildPdf($data, $model)
	{
		global $langs, $mysoc;

		// The document is issued in the language of the thirdparty; the
		// screen keeps the language of the user.
		if (!empty($data['client']->default_lang)) {
			$langs->setDefaultLang($data['client']->default_lang);
		}
		$langs->loadLangs(array("companies", "bills", "payments", "extraitcompte@extraitcompte"));

		$statement = new ExtraitCompte($this->db);

		$pdf = pdf_getInstance(array($this->page_largeur, $this->page_hauteur));

		$default_font_size = pdf_getPDFFontSize($langs);

		if (class_exists('TCPDF')) {
			$pdf->setPrintHeader(false);
			$pdf->setPrintFooter(false);
		}
		$pdf->SetFont(pdf_getPDFFont($langs));
		$pdf->SetMargins($this->marge_gauche, $this->marge_haute, $this->marge_droite);
		$pdf->setAutoPageBreak(false, 0);

		$pdf->SetTitle($langs->transnoentities('ExtraitCompte').' - '.(string) $data['client']->name);
		$pdf->SetCreator('Dolibarr '.DOL_VERSION);
		$pdf->SetAuthor($langs->transnoentities((string) $mysoc->name));

		// Mention repeated on every continuation page of a model table
		$continuation = $langs->transnoentities('ReportPeriodInfo', $statement->printDay($data['start']), $statement->printDay($data['end']))
			.' - '.$langs->transnoentities('ExtractionDate', dol_print_date(dol_now(), 'day'));

		foreach ($this->exportModels($model) as $one_model) {
			$pdf->AddPage();
			$tab_top = $this->pdfPageHead($pdf, $statement, $data, $one_model, $default_font_size);
			$this->pdfTableMatrix($pdf, $statement->getTableMatrix($data, $one_model), $tab_top, $default_font_size, $continuation);
		}

		// Core footer on every page (free text EXTRAITCOMPTE_FREE_TEXT)
		$nbpages = $pdf->getPage();
		for ($page = 1; $page <= $nbpages; $page++) {
			$pdf->setPage($page);
			pdf_pagefoot($pdf, $langs, 'EXTRAITCOMPTE_FREE_TEXT', $mysoc, $this->marge_basse, $this->marge_gauche, $this->page_hauteur, null, 0, 0);
		}

		return $pdf;
	}

	/**
	 * Generate the PDF of the statement and attach it to the documents
	 * of the thirdparty (FR-13): the file lands in the thirdparty
	 * document directory and is indexed in the ECM (llx_ecm_files,
	 * src_object_type 'societe'), so a copy stays on the card before
	 * any email is sent. Its name starts with the day date and carries
	 * the ECM id just before the extension, the rest is the export
	 * base name: {Y-m-d}_{base}_{ecm_id}.pdf.
	 *
	 * The generation and the attachment are gated here as well (FR-7,
	 * FR-13): the statement right (read) and the email right (send) are
	 * required, so no caller can generate or attach the file without
	 * them - and without the file, nothing can be sent.
	 *
	 * @param ExtraitCompteData $data Prepared statement data
	 * @param string $model Statement code ('all' = every model, one per page)
	 * @param Societe $thirdparty Thirdparty the file is attached to
	 * @return array{fullpath:string,filename:string,ecm_id:int}|false Full path, file name and ECM id, false on failure
	 */
	public function attachStatementPdf($data, $model, $thirdparty)
	{
		global $conf, $user;

		require_once DOL_DOCUMENT_ROOT.'/ecm/class/ecmfiles.class.php';
		// addFileIntoDatabaseIndex() lives in files.lib.php, which the
		// page context does not always load: without it the attach
		// fails with a fatal "undefined function" (seen as a 400 from
		// the web server on the send-by-email action).
		require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';

		if (!$user->hasRight('extraitcompte', 'read') || !$user->hasRight('extraitcompte', 'send')) {
			accessforbidden();
		}

		$entity = !empty($thirdparty->entity) ? (int) $thirdparty->entity : (int) $conf->entity;
		$dir = $conf->societe->multidir_output[$entity].'/'.((int) $thirdparty->id);
		if (!is_dir($dir) && dol_mkdir($dir) < 0) {
			setEventMessages('ErrorFailedToCreateDir', array($dir), 'errors');
			return false;
		}

		$pdf = $this->buildPdf($data, $model);

		// The ECM id is part of the final name, so the file is written
		// under its base name first, indexed to learn the id, then
		// renamed with the id and the index row updated.
		$basename = date('Y-m-d').'_'.$this->exportBasename($data, $model);
		$provisional = $basename.'.pdf';
		$pdf->Output($dir.'/'.$provisional, 'F');

		$ecm_id = addFileIntoDatabaseIndex($dir, $provisional, '', 'generated', 0, $thirdparty);
		if (!is_int($ecm_id) || $ecm_id <= 0) {
			dol_delete_file($dir.'/'.$provisional);
			setEventMessages('ErrorFailedToAddFileIntoDatabaseIndex', null, 'errors');
			return false;
		}

		$filename = $basename.'_'.$ecm_id.'.pdf';
		if (!rename($dir.'/'.$provisional, $dir.'/'.$filename)) {
			dol_delete_file($dir.'/'.$provisional);
			setEventMessages('ErrorFailedToRenameFile', null, 'errors');
			return false;
		}

		$ecmfile = new EcmFiles($this->db);
		if ($ecmfile->fetch($ecm_id) > 0) {
			$ecmfile->filename = $filename;
			$ecmfile->update($user);
		}

		return array('fullpath' => $dir.'/'.$filename, 'filename' => $filename, 'ecm_id' => $ecm_id);
	}

	/**
	 * Page head of one statement model, like the head of the core PDF
	 * templates: logo or emitter name top left, title, client and period
	 * top right, emitter and client addresses, then the mention that the
	 * statement is issued under all reserves. Returns the Y of the table
	 * top.
	 *
	 * @param TCPDF $pdf PDF
	 * @param ExtraitCompte $statement Statement, for the model labels
	 * @param ExtraitCompteData $data Prepared statement data
	 * @param string $model Statement code
	 * @param float|int $default_font_size Default font size
	 * @return float Y position of the table top
	 */
	private function pdfPageHead($pdf, $statement, $data, $model, $default_font_size)
	{
		global $conf, $langs, $mysoc;

		pdf_pagehead($pdf, $langs, $this->page_hauteur);

		$models = $statement->getModels();
		$model_label = isset($models[$model]) ? $models[$model] : $model;

		$pdf->SetTextColor(0, 0, 60);
		$pdf->SetDrawColor(128, 128, 128);

		// Logo top left (or the emitter name when there is none)
		$posy = $this->marge_haute;
		if (!empty($mysoc->logo)) {
			$logo = $conf->mycompany->dir_output.'/logos/'.$mysoc->logo;
			if (is_readable($logo)) {
				$height = pdf_getHeightForLogo($logo);
				$pdf->Image($logo, $this->marge_gauche, $posy, 0.0, $height);
			}
		} else {
			$pdf->SetXY($this->marge_gauche, $posy);
			$pdf->SetFont('', '', $default_font_size - 1);
			$pdf->MultiCell(60, 4, $langs->transnoentities((string) $mysoc->name), 0, 'L');
		}

		// Title, model, client and period top right
		$posx = $this->page_largeur - $this->marge_droite - 100;
		$pdf->SetFont('', 'B', $default_font_size + 3);
		$pdf->SetXY($posx, $posy);
		$pdf->MultiCell(100, 4, $langs->transnoentities('ExtraitCompte').' - '.$model_label, '', 'R');
		$pdf->SetFont('', '', $default_font_size);
		$posy += 7;
		$pdf->SetXY($posx, $posy);
		$pdf->MultiCell(100, 4, $langs->transnoentities('ThirdParty').' : '.(string) $data['client']->name, '', 'R');
		$posy += 5;
		$pdf->SetXY($posx, $posy);
		$pdf->MultiCell(100, 4, $langs->transnoentities('ReportPeriodInfo', $statement->printDay($data['start']), $statement->printDay($data['end'])), '', 'R');
		$posy += 5;
		$pdf->SetXY($posx, $posy);
		$pdf->MultiCell(100, 4, $langs->transnoentities('ExtractionDate', dol_print_date(dol_now(), 'day')), '', 'R');
		$posy += 5;
		$pdf->SetXY($posx, $posy);
		$pdf->MultiCell(100, 4, $statement->getCurrencyLine(), '', 'R');

		// Addresses (emitter left, client right)
		$posy = max($posy + 7, $this->marge_haute + 14);
		$pdf->SetFont('', '', $default_font_size - 2);
		$pdf->SetXY($this->marge_gauche, $posy);
		$emitter = $langs->transnoentities((string) $mysoc->name);
		if ((string) $mysoc->address !== '') {
			$emitter .= "\n".(string) $mysoc->address;
		}
		$emitter .= "\n".(string) $mysoc->zip.' '.(string) $mysoc->town;
		$pdf->MultiCell(85, 3, $emitter, 0, 'L');

		$pdf->SetXY($posx, $posy);
		$client = (string) $data['client']->name;
		if ((string) $data['client']->address !== '') {
			$client .= "\n".(string) $data['client']->address;
		}
		$client .= "\n".(string) $data['client']->zip.' '.(string) $data['client']->town;
		$pdf->MultiCell(100, 3, $client, 0, 'R');

		// Statement under all reserves (FR-9): printed in the head of
		// every model, before its table
		$posy += 13;
		$pdf->SetFont('', 'B', $default_font_size - 1);
		$pdf->SetXY($this->marge_gauche, $posy);
		$pdf->MultiCell(0, 4, $langs->transnoentities('StatementUnderReserve'), 0, 'L');

		$pdf->SetTextColor(0, 0, 0);
		$pdf->SetFont('', '', $default_font_size);

		return $posy + 8;
	}

	/**
	 * Column header row of a statement table.
	 *
	 * @param TCPDF $pdf PDF
	 * @param ExtraitCompteMatrix $matrix Table matrix
	 * @param array<int,float> $widths Column widths (mm)
	 * @param float|int $font_size Font size of the table
	 * @return void
	 */
	private function pdfTableHeader($pdf, $matrix, $widths, $font_size)
	{
		global $langs;

		$pdf->SetFillColor(220, 220, 220);
		$pdf->SetDrawColor(150, 150, 150);
		$pdf->SetFont('', 'B', $font_size);

		// Lines each label needs at its column width (the cell padding
		// kept aside): a wrapped header must never write over the first
		// data row, so the header band is as tall as the tallest label
		// and the shorter labels are padded to keep the grid aligned.
		$headerlines = array();
		$maxlines = 1;
		foreach ($matrix['columns'] as $i => $label) {
			$need = (float) $pdf->GetStringWidth($langs->convToOutputCharset($label));
			$headerlines[$i] = max(1, (int) ceil($need / max(1.0, $widths[$i] - 2.0)));
			$maxlines = max($maxlines, $headerlines[$i]);
		}

		$tab_top = $pdf->GetY();
		foreach ($matrix['columns'] as $i => $label) {
			$text = str_repeat("\n", $maxlines - $headerlines[$i]).$langs->convToOutputCharset($label);
			$pdf->MultiCell($widths[$i], 5, $text, 1, 'C', true, 0);
		}
		$pdf->SetXY($this->marge_gauche, $tab_top + $maxlines * 5);
	}

	/**
	 * Table of one statement model: column widths from the matrix
	 * weights, column header repeated on every page, body rows and
	 * total row, with a light grid like the core report tables.
	 *
	 * @param TCPDF $pdf PDF
	 * @param ExtraitCompteMatrix $matrix Table matrix
	 * @param float|int $tab_top Y position of the table top
	 * @param float|int $default_font_size Default font size
	 * @param string $continuation Period/date mention repeated on continuation pages
	 * @return void
	 */
	private function pdfTableMatrix($pdf, $matrix, $tab_top, $default_font_size, $continuation = '')
	{
		global $langs;

		$usable = $this->page_largeur - $this->marge_gauche - $this->marge_droite;
		$sum_weights = 0;
		foreach ($matrix['weights'] as $weight) {
			$sum_weights += $weight;
		}
		$last_index = count($matrix['weights']) - 1;
		$widths = array();
		$used = 0.0;
		foreach ($matrix['weights'] as $i => $weight) {
			if ($i == $last_index) {
				$widths[$i] = round($usable - $used, 2);
			} else {
				$widths[$i] = round($usable * $weight / max(1, $sum_weights), 2);
				$used += $widths[$i];
			}
		}

		$font_size = count($matrix['columns']) > 7 ? $default_font_size - 3 : $default_font_size - 2;

		$pdf->SetXY($this->marge_gauche, $tab_top);
		$this->pdfTableHeader($pdf, $matrix, $widths, $font_size);

		$bottom = $this->page_hauteur - $this->marge_basse - 14;

		$allrows = $matrix['rows'];
		$allrows[] = $matrix['total'];

		$y = $pdf->GetY();
		foreach ($allrows as $index => $row) {
			$is_total = ($index == count($allrows) - 1);

			// Row height from the tallest cell: every segment of the
			// cell (the explicit line breaks included), with a wrap
			// estimate from the column width at the font size
			$height = 4.0;
			foreach ($row as $i => $cell) {
				$chars = max(4, (int) (($widths[$i] - 2.0) * 5.15 / max(6, $font_size)));
				$lines = 0;
				foreach (explode("\n", (string) $cell) as $segment) {
					$lines += max(1, (int) ceil(strlen($segment) / $chars));
				}
				$height = max($height, $lines * 3.0 + 1.0);
			}

			if ($y + $height > $bottom) {
				$pdf->AddPage();
				$pdf->SetFont('', '', max(6, $font_size - 1));
				$pdf->SetXY($this->marge_gauche, $this->marge_haute);
				if ($continuation !== '') {
					$pdf->MultiCell(0, 4, $langs->convToOutputCharset($continuation), 0, 'L');
				}
				$pdf->SetXY($this->marge_gauche, $pdf->GetY() + 2);
				$this->pdfTableHeader($pdf, $matrix, $widths, $font_size);
				$y = $pdf->GetY();
			}

			$pdf->SetXY($this->marge_gauche, $y);
			if ($is_total) {
				$pdf->SetFont('', 'B', $font_size);
				$pdf->SetFillColor(230, 230, 230);
			} else {
				// Row style of the matrix (italic opening line), as a
				// TCPDF font code
				$style = isset($matrix['row_styles'][$index]) ? (string) $matrix['row_styles'][$index] : '';
				$pdf->SetFont('', $style, $font_size);
			}
			$pdf->SetDrawColor(190, 190, 190);
			foreach ($row as $i => $cell) {
				$align = $matrix['aligns'][$i] == 'R' ? 'R' : 'L';
				$pdf->MultiCell($widths[$i], $height, $langs->convToOutputCharset((string) $cell), 1, $align, $is_total, 0);
			}
			$y += $height;
			$pdf->SetXY($this->marge_gauche, $y);
		}
	}

	/**
	 * Stream the statement as an XLSX (FR-10) with PhpSpreadsheet, the
	 * same library as the core Excel export driver: title, reserve
	 * mention, header, rows and total row; 'all' exports one sheet per
	 * model, named after the model code.
	 *
	 * @param ExtraitCompteData $data Prepared statement data
	 * @param string $model Statement code ('all' = one sheet per model)
	 * @return void
	 */
	public function streamXlsx($data, $model)
	{
		global $langs;

		require_once DOL_DOCUMENT_ROOT.'/includes/phpoffice/phpspreadsheet/src/autoloader.php';
		require_once DOL_DOCUMENT_ROOT.'/includes/Psr/autoloader.php';
		require_once PHPEXCELNEW_PATH.'Spreadsheet.php';

		// The document is issued in the language of the thirdparty; the
		// screen keeps the language of the user.
		if (!empty($data['client']->default_lang)) {
			$langs->setDefaultLang($data['client']->default_lang);
		}
		$langs->loadLangs(array("companies", "bills", "payments", "extraitcompte@extraitcompte"));

		$statement = new ExtraitCompte($this->db);

		$spreadsheet = new Spreadsheet();

		$sheet_index = 0;
		foreach ($this->exportModels($model) as $one_model) {
			$sheet = $sheet_index === 0 ? $spreadsheet->getActiveSheet() : $spreadsheet->createSheet();
			// Sheet tab in the document language, not the raw model code
			// (Excel caps sheet titles at 31 chars)
			$models = $statement->getModels();
			$sheet->setTitle(substr(isset($models[$one_model]) ? $models[$one_model] : $one_model, 0, 31));

			$sheet->setCellValue('A1', $statement->getStatementTitle($data));
			$sheet->getStyle('A1')->getFont()->setBold(true);
			$sheet->getStyle('A1')->getFont()->setSize(12);
			$sheet->setCellValue('A2', $langs->transnoentities('StatementUnderReserve'));
			$sheet->getStyle('A2')->getFont()->setItalic(true);
			$sheet->setCellValue('A3', $langs->transnoentities('ReportPeriodInfo', $statement->printDay($data['start']), $statement->printDay($data['end'])));
			$sheet->setCellValue('A4', $langs->transnoentities('ExtractionDate', dol_print_date(dol_now(), 'day')));
			$sheet->setCellValue('A5', $statement->getCurrencyLine());

			$matrix = $statement->getTableMatrix($data, $one_model);

			$row_num = 6;
			$col = 0;
			foreach ($matrix['columns'] as $label) {
				$sheet->setCellValueByColumnAndRow($col + 1, $row_num, $label);
				$col++;
			}
			$sheet->getStyle('A'.$row_num.':'.$this->sheetRangeEnd($matrix, $row_num))->getFont()->setBold(true);

			$row_num++;
			foreach ($matrix['rows'] as $row_index => $row) {
				$col = 0;
				foreach ($row as $cell) {
					$sheet->setCellValueByColumnAndRow($col + 1, $row_num, $cell);
					$col++;
				}
				// Row style of the matrix (italic opening line), as a
				// TCPDF font code
				if (isset($matrix['row_styles'][$row_index])) {
					$font = $sheet->getStyle('A'.$row_num.':'.$this->sheetRangeEnd($matrix, $row_num))->getFont();
					if ($matrix['row_styles'][$row_index] === 'I') {
						$font->setItalic(true);
					} elseif ($matrix['row_styles'][$row_index] === 'B') {
						$font->setBold(true);
					}
				}
				$row_num++;
			}

			$col = 0;
			foreach ($matrix['total'] as $cell) {
				$sheet->setCellValueByColumnAndRow($col + 1, $row_num, $cell);
				$col++;
			}
			$sheet->getStyle('A'.$row_num.':'.$this->sheetRangeEnd($matrix, $row_num))->getFont()->setBold(true);

			// Visible line breaks in the cells holding several lines (the
			// payments column of the classic model joins them with "\n"):
			// Excel wraps a cell only when its style asks for it
			$sheet->getStyle('A6:'.$this->sheetRangeEnd($matrix, $row_num))->getAlignment()->setWrapText(true);

			$col_count = count($matrix['columns']);
			for ($col = 0; $col < $col_count; $col++) {
				$sheet->getColumnDimension(chr(65 + $col))->setAutoSize(true);
			}

			$sheet_index++;
		}

		$filename = $this->exportFilename($data, $model, 'xlsx');

		$writer = new Xlsx($spreadsheet);
		$tmpfile = tempnam(sys_get_temp_dir(), 'extraitcompte');
		if ($tmpfile === false) {
			setEventMessages('Failed to create the temporary file of the XLSX export', null, 'errors');
			return;
		}
		$writer->save($tmpfile);

		// Guarded: when some output was already sent (test runners),
		// header() would raise a warning instead of setting the headers
		if (!headers_sent()) {
			header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
			header('Content-Disposition: attachment; filename="'.$filename.'"');
			header('Content-Length: '.(string) filesize($tmpfile));
		}

		readfile($tmpfile);
		unlink($tmpfile);
	}

	/**
	 * Last cell reference of a matrix row (A..Z columns).
	 *
	 * @param ExtraitCompteMatrix $matrix Table matrix
	 * @param int $row_num Row number (1 based)
	 * @return string Cell reference like I4
	 */
	private function sheetRangeEnd($matrix, $row_num)
	{
		return chr(64 + count($matrix['columns'])).$row_num;
	}
}
