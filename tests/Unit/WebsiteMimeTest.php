<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

class WebsiteMimeTest extends TestCase
{
    public function test_sales_mail_is_converted_to_text_and_attachment_names_only(): void
    {
        $script = <<<'PY'
import runpy,sys,json
from email.message import EmailMessage
module=runpy.run_path(sys.argv[1])
m=EmailMessage()
m['Subject']='箱梁询价'
m['From']='Buyer <test@example.org>'
m.set_content('<html><head><title>trash</title></head><body><p>Bridge quote</p><script>hidden()</script><img src="https://invalid.invalid/"></body></html>',subtype='html')
m.add_attachment(b'PRIVATE-ARCHIVE',maintype='application',subtype='octet-stream',filename='图纸.pdf')
text=m.as_bytes()
print(json.dumps(module['parse_item'](text,17,len(text))))
PY;
        $process = new Process(['python3', '-I', '-c', $script, dirname(__DIR__, 2).'/scripts/website_mail.py']);
        $process->mustRun();
        $mail = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('Bridge quote', $mail['message']);
        $this->assertSame('箱梁询价', $mail['subject']);
        $this->assertSame(['图纸.pdf'], $mail['attachments']);
        $this->assertSame('test@example.org', $mail['email']);
        $this->assertStringNotContainsString('PRIVATE-ARCHIVE', $process->getOutput());
    }
}
