# Builds the PDF fixtures in this folder:
#   python3 make-fixtures.py OUT_DIR /path/to/DejaVuSans.ttf counties.json
import sys, io
from pypdf import PdfReader, PdfWriter
src='/home/user/datascan/data/iebc/2022/rov_per_county.pdf'
out=sys.argv[1]
# 1. every page rotated 90 degrees (the page content is unchanged; viewers turn it)
w=PdfWriter(clone_from=src)
for p in w.pages: p.rotate(90)
w.write(out+'/county-rotated.pdf')
# 2. password protected (opens without a password, but encrypted)
w=PdfWriter(clone_from=src); w.encrypt(user_password='', owner_password='x', algorithm='AES-128'); w.write(out+'/county-encrypted.pdf')
# 3. a damaged copy: the cross-reference offsets point nowhere
d=open(src,'rb').read()
i=d.rfind(b'startxref')
open(out+'/county-bad-xref.pdf','wb').write(d[:i]+b'startxref\n999999999\n%%EOF\n')
# 4. a table drawn with reportlab, standard Helvetica (no widths in the file) and an embedded TrueType font
from reportlab.pdfgen import canvas
from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.ttfonts import TTFont
import json
rows=json.load(open(sys.argv[3]))  # [[code, name, voters], ...] from rov_per_county.pdf
for name,font in (('helvetica','Helvetica'),('ttf','DejaVu')):
    if font=='DejaVu':
        pdfmetrics.registerFont(TTFont('DejaVu', sys.argv[2]))
    c=canvas.Canvas(f'{out}/county-{name}.pdf',pagesize=(612,792))
    c.setFont(font,10)
    c.drawString(60,740,'REGISTERED VOTERS PER COUNTY FOR THE 2022 GENERAL ELECTION')
    c.drawString(60,720,'County Code'); c.drawString(140,720,'County Name'); c.drawRightString(540,720,'Registered Voters')
    y=700
    for code,n,v in rows:
        if y < 60:
            c.showPage(); c.setFont(font,10); y=740
        c.drawString(70,y,code); c.drawString(140,y,n); c.drawRightString(540,y,f'{v:,}'); y-=14
    c.drawString(140,y,'Total'); c.drawRightString(540,y,f'{sum(r[2] for r in rows):,}')
    c.save()
