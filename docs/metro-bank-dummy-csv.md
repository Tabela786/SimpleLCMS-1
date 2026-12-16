# Dummy Metro Bank client-account CSV

This is **not** a real Metro Bank export. Godwin Austen's live export was not available when this was written, so the system ships a stand-in. The real file, when you have one, does not need to match this layout. On the first upload you tell the system which column is which, and it remembers that for the firm.

The sample file is `resources/samples/metro-bank-client-account-dummy.csv`. It is also on the reconciliation screen: **Download a dummy Metro Bank CSV**. The names and amounts are made up.

## Columns

| Column | Meaning |
| --- | --- |
| Date | UK date, day first: `16.12.2026`, `16/12/2026` or `2026-12-16` |
| Description | What the bank printed. A reference such as `REF-1001` in the text is used to suggest a match |
| Money In | Money paid into the client account. Leave blank if there is none |
| Money Out | Money paid out of the client account. Leave blank if there is none |
| Balance | Balance after that line. Optional, but the sample includes it so a missing line can be spotted |

One amount per line. Do not put a figure in both Money In and Money Out.

The first row must be the column names. The sample looks like this:

```
Date,Description,Money In,Money Out,Balance
01.12.2026,BACS receipt REF-1001 A. Example on account,1500.00,,1500.00
03.12.2026,Cheque 100234 counsel fee dummy matter,,250.00,1250.00
05.12.2026,Faster payment REF-1002 B. Sample,320.50,,1570.50
08.12.2026,Bank charges dummy not in the cash book,,12.00,1558.50
```

You can still reconcile with no file at all: type the closing balance from the paper statement and tick the cash book.
