import 'dart:convert';
import 'dart:io';

import 'package:flutter/foundation.dart';
import 'package:path/path.dart' as p;
import 'package:path_provider/path_provider.dart';
import 'package:truck_ledger_editor/services/zip_writer.dart';

/// 从管理端拉取的账本 JSON 生成简易 Excel（圈次总览 + 各圈费用明细）。
///
/// 不依赖 `package:excel`（其强制 archive 3.x，与 image 4.x 冲突）。
class AdminLedgerExcel {
  AdminLedgerExcel._();

  static Future<List<int>> buildBytes(
    Map<String, dynamic> ledger, {
    String title = '账本',
  }) async {
    final sheets = <_SheetData>[];
    final overviewRows = <List<String>>[
      [
        '序号',
        '起点',
        '终点',
        '开始',
        '结束',
        '运费',
        '费用合计',
        '垫付合计',
        '已交账',
        '已结工资',
        '备注',
      ],
    ];

    final rounds = (ledger['rounds'] as List?) ?? const [];
    for (var i = 0; i < rounds.length; i++) {
      final r = (rounds[i] as Map).cast<String, dynamic>();
      final expenses = (r['expenses'] as List?) ?? const [];
      final advances = (r['advances'] as List?) ??
          (r['cashAdvances'] as List?) ??
          const [];
      double expSum = 0;
      double advSum = 0;
      for (final e in expenses) {
        if (e is Map) expSum += _num(e['amount']);
      }
      for (final a in advances) {
        if (a is Map) advSum += _num(a['amount']);
      }
      overviewRows.add([
        '${i + 1}',
        '${r['startPlace'] ?? r['start_place'] ?? ''}',
        '${r['endPlace'] ?? r['end_place'] ?? ''}',
        _fmtTime(r['startTime'] ?? r['start_time']),
        _fmtTime(r['endTime'] ?? r['end_time']),
        '${_num(r['freight'] ?? r['freightAmount'] ?? r['freight_amount'])}',
        '$expSum',
        '$advSum',
        _bool(r['settled'] ?? r['accountSettled'] ?? r['account_settled'])
            ? '是'
            : '否',
        _bool(r['wageSettled'] ?? r['wage_settled']) ? '是' : '否',
        '${r['note'] ?? r['remark'] ?? ''}',
      ]);

      final detailRows = <List<String>>[
        ['类型', '分类/说明', '金额', '备注'],
      ];
      for (final e in expenses) {
        if (e is! Map) continue;
        detailRows.add([
          '费用',
          '${e['category'] ?? e['title'] ?? e['name'] ?? ''}',
          '${_num(e['amount'])}',
          '${e['note'] ?? e['remark'] ?? ''}',
        ]);
      }
      for (final a in advances) {
        if (a is! Map) continue;
        detailRows.add([
          '垫付',
          '${a['title'] ?? a['name'] ?? ''}',
          '${_num(a['amount'])}',
          '${a['note'] ?? a['remark'] ?? ''}',
        ]);
      }
      final legs =
          (r['routeLegs'] as List?) ?? (r['legs'] as List?) ?? const [];
      for (final leg in legs) {
        if (leg is! Map) continue;
        detailRows.add([
          '路线',
          '${leg['from'] ?? leg['start'] ?? leg['loadPlace'] ?? ''} → ${leg['to'] ?? leg['end'] ?? leg['unloadPlace'] ?? ''}',
          '0',
          '${leg['note'] ?? ''}',
        ]);
      }
      var sheetName = '圈${i + 1}';
      if (sheetName.length > 31) sheetName = sheetName.substring(0, 31);
      sheets.add(_SheetData(name: sheetName, rows: detailRows));
    }

    sheets.insert(0, _SheetData(name: '圈次总览', rows: overviewRows));
    final bytes = await _encodeXlsx(sheets);
    if (kDebugMode) {
      // ignore: avoid_print
      print('excel bytes ${bytes.length} for $title');
    }
    return bytes;
  }

  static Future<List<int>> _encodeXlsx(List<_SheetData> sheets) async {
    final tmpDir = await getTemporaryDirectory();
    final file = File(
      p.join(
        tmpDir.path,
        'admin_ledger_${DateTime.now().millisecondsSinceEpoch}.xlsx',
      ),
    );
    final zip = ZipWriter(file);
    zip.addFile('[Content_Types].xml', _utf8(_contentTypesXml(sheets.length)));
    zip.addFile('_rels/.rels', _utf8(_relsXml));
    zip.addFile('xl/workbook.xml', _utf8(_workbookXml(sheets)));
    zip.addFile('xl/_rels/workbook.xml.rels', _utf8(_workbookRelsXml(sheets.length)));
    zip.addFile('xl/styles.xml', _utf8(_stylesXml));
    for (var i = 0; i < sheets.length; i++) {
      zip.addFile(
        'xl/worksheets/sheet${i + 1}.xml',
        _utf8(_sheetXml(sheets[i].rows)),
      );
    }
    zip.closeSync();
    final out = await file.readAsBytes();
    try {
      await file.delete();
    } catch (_) {}
    return out;
  }

  static Uint8List _utf8(String s) => Uint8List.fromList(utf8.encode(s));

  static String _esc(String s) => s
      .replaceAll('&', '&amp;')
      .replaceAll('<', '&lt;')
      .replaceAll('>', '&gt;')
      .replaceAll('"', '&quot;');

  static String _colName(int index) {
    var n = index;
    final chars = <int>[];
    while (n >= 0) {
      chars.add(65 + (n % 26));
      n = (n ~/ 26) - 1;
    }
    return String.fromCharCodes(chars.reversed);
  }

  static String _sheetXml(List<List<String>> rows) {
    final buf = StringBuffer();
    buf.write(
      '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
      '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
      '<sheetData>',
    );
    for (var r = 0; r < rows.length; r++) {
      buf.write('<row r="${r + 1}">');
      final row = rows[r];
      for (var c = 0; c < row.length; c++) {
        final ref = '${_colName(c)}${r + 1}';
        buf.write(
          '<c r="$ref" t="inlineStr"><is><t>${_esc(row[c])}</t></is></c>',
        );
      }
      buf.write('</row>');
    }
    buf.write('</sheetData></worksheet>');
    return buf.toString();
  }

  static String _workbookXml(List<_SheetData> sheets) {
    final buf = StringBuffer();
    buf.write(
      '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
      '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
      'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
      '<sheets>',
    );
    for (var i = 0; i < sheets.length; i++) {
      buf.write(
        '<sheet name="${_esc(sheets[i].name)}" sheetId="${i + 1}" r:id="rId${i + 1}"/>',
      );
    }
    buf.write('</sheets></workbook>');
    return buf.toString();
  }

  static String _workbookRelsXml(int sheetCount) {
    final buf = StringBuffer();
    buf.write(
      '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
      '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
      '<Relationship Id="rIdStyles" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>',
    );
    for (var i = 0; i < sheetCount; i++) {
      buf.write(
        '<Relationship Id="rId${i + 1}" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet${i + 1}.xml"/>',
      );
    }
    buf.write('</Relationships>');
    return buf.toString();
  }

  static String _contentTypesXml(int sheetCount) {
    final buf = StringBuffer();
    buf.write(
      '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
      '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
      '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
      '<Default Extension="xml" ContentType="application/xml"/>'
      '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
      '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>',
    );
    for (var i = 0; i < sheetCount; i++) {
      buf.write(
        '<Override PartName="/xl/worksheets/sheet${i + 1}.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>',
      );
    }
    buf.write('</Types>');
    return buf.toString();
  }

  static const _relsXml =
      '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
      '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
      '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
      '</Relationships>';

  static const _stylesXml =
      '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
      '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
      '<fonts count="1"><font><sz val="11"/><name val="Calibri"/></font></fonts>'
      '<fills count="1"><fill><patternFill patternType="none"/></fill></fills>'
      '<borders count="1"><border/></borders>'
      '<cellStyleXfs count="1"><xf/></cellStyleXfs>'
      '<cellXfs count="1"><xf/></cellXfs>'
      '</styleSheet>';

  static double _num(dynamic v) {
    if (v is num) return v.toDouble();
    return double.tryParse('$v') ?? 0;
  }

  static bool _bool(dynamic v) {
    if (v is bool) return v;
    if (v is num) return v != 0;
    final s = '$v'.toLowerCase();
    return s == 'true' || s == '1' || s == 'yes';
  }

  static String _fmtTime(dynamic v) {
    if (v == null) return '';
    if (v is num) {
      final ms = v.toInt();
      final dt = DateTime.fromMillisecondsSinceEpoch(ms);
      return dt.toIso8601String().replaceFirst('T', ' ').substring(0, 16);
    }
    return '$v';
  }
}

class _SheetData {
  _SheetData({required this.name, required this.rows});
  final String name;
  final List<List<String>> rows;
}
