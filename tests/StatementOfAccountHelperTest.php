<?php

use App\StatementOfAccountHelper;
use PHPUnit\Framework\TestCase;

final class StatementOfAccountHelperTest extends TestCase
{
    private function camt(string $remittance): string
    {
        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.052.001.02">
  <BkToCstmrAcctRpt>
    <GrpHdr><MsgId>1</MsgId><CreDtTm>2026-11-30T12:00:00</CreDtTm></GrpHdr>
    <Rpt>
      <Id>1</Id>
      <CreDtTm>2026-11-30T12:00:00</CreDtTm>
      <Acct><Id><IBAN>DE93500105176891219573</IBAN></Id></Acct>
      <Ntry>
        <Amt Ccy="EUR">42.00</Amt>
        <CdtDbtInd>DBIT</CdtDbtInd>
        <Sts>BOOK</Sts>
        <BookgDt><Dt>2026-11-02</Dt></BookgDt>
        <ValDt><Dt>2026-11-02</Dt></ValDt>
        <BkTxCd/>
        <NtryDtls>
          <TxDtls>
            <RltdPties><Cdtr><Nm>Example GmbH</Nm></Cdtr></RltdPties>
            <RmtInf>$remittance</RmtInf>
          </TxDtls>
        </NtryDtls>
      </Ntry>
    </Rpt>
  </BkToCstmrAcctRpt>
</Document>
XML;
    }

    public function test_remittance_lines_are_joined_as_sent(): void
    {
        // as ING sends it: lines of 35 characters, split within words
        $transactions = StatementOfAccountHelper::parse_camt_xml($this->camt(
            '<Ustrd>Rechnungsnr.: 2026-4711 / Kundennum</Ustrd>' .
            '<Ustrd>mer: 0815</Ustrd>'
        ));
        $this->assertCount(1, $transactions);
        $this->assertSame(
            'Rechnungsnr.: 2026-4711 / Kundennummer: 0815',
            $transactions[0]->getStructuredDescription()['SVWZ']
        );
    }

    public function test_shorter_remittance_lines_are_parts_of_their_own(): void
    {
        // as ING sends a card payment: each line a field
        $transactions = StatementOfAccountHelper::parse_camt_xml($this->camt(
            '<Ustrd>NR XXXX 1234 BERLIN DE</Ustrd>' .
            '<Ustrd>KAUFUMSATZ</Ustrd>' .
            '<Ustrd>01.11 42.00</Ustrd>'
        ));
        $this->assertSame(
            'NR XXXX 1234 BERLIN DE KAUFUMSATZ 01.11 42.00',
            $transactions[0]->getStructuredDescription()['SVWZ']
        );
    }

    public function test_a_single_remittance_line(): void
    {
        $transactions = StatementOfAccountHelper::parse_camt_xml($this->camt(
            '<Ustrd>Miete November</Ustrd>'
        ));
        $this->assertSame(
            'Miete November',
            $transactions[0]->getStructuredDescription()['SVWZ']
        );
    }
}
