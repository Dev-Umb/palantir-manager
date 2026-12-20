<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class BusinessUploadRouteConfigurationTest extends TestCase
{
    public function test_only_steel_demos_accept_512_mib_plus_multipart_overhead(): void
    {
        $configuration = file_get_contents(__DIR__.'/../../deploy/nginx/palantir-steel-girder-uploads.conf');
        $this->assertSame(1, preg_match('~location = /steel-girder-projects/demos \{([^}]+)\}~', $configuration, $demo));
        $this->assertStringContainsString('client_max_body_size 513m;', $demo[1]);
        $this->assertStringContainsString('upload_max_filesize=512M', $demo[1]);
        $this->assertStringContainsString('post_max_size=513M', $demo[1]);
        $this->assertSame(1, substr_count($configuration, 'upload_max_filesize=512M'));
        foreach (['drawings' => 200, 'material' => 10] as $endpoint => $limit) {
            $this->assertSame(1, preg_match('~location \x7e "([^"]+/'.$endpoint.'\$)" \{([^}]+)\}~', $configuration, $matches));
            $this->assertMatchesRegularExpression('~'.$matches[1].'~', '/steel-girder-projects/projects/01a003c0-5cea-7366-ab2a-d0fdf19fdaec/'.$endpoint);
            $this->assertDoesNotMatchRegularExpression('~'.$matches[1].'~', '/steel-girder-projects/demos');
            $this->assertStringContainsString('upload_max_filesize='.$limit.'M', $matches[2]);
        }
    }

    public function test_reimbursement_upload_accepts_one_hundred_mib_with_multipart_overhead(): void
    {
        $configuration = file_get_contents(__DIR__.'/../../deploy/nginx/palantir-business-uploads.conf');
        $this->assertSame(1, preg_match('~location = /reimbursements/uploads \{([^}]+)\}~', $configuration, $matches));
        $this->assertStringContainsString('client_max_body_size 101m;', $matches[1]);
        $this->assertStringContainsString('upload_max_filesize=100M', $matches[1]);
        $this->assertStringContainsString('post_max_size=101M', $matches[1]);
    }

    public function test_numeric_creation_and_uuid_updates_receive_business_upload_limits_only(): void
    {
        $configuration = file_get_contents(__DIR__.'/../../deploy/nginx/palantir-business-uploads.conf');
        preg_match('/location ~ "([^"]+)"/', $configuration, $matches);
        $pattern = '~'.$matches[1].'~';
        foreach (['/objects/4', '/objects/123', '/records/01a003c0-5cea-7366-ab2a-d0fdf19fdaec', '/objects/01a003c0-5cea-7366-ab2a-d0fdf19fdaec'] as $path) {
            $this->assertSame(1, preg_match($pattern, $path), $path);
        }
        foreach (['/objects/project', '/records/4', '/objects/4/files', '/login', '/reimbursements/uploads'] as $path) {
            $this->assertSame(0, preg_match($pattern, $path), $path);
        }
        $this->assertStringContainsString('upload_max_filesize=100M', $configuration);
        $this->assertStringContainsString('post_max_size=201M', $configuration);
        $this->assertStringContainsString('client_max_body_size 201m;', $configuration);
    }

    public function test_only_the_excel_template_endpoint_receives_the_twenty_mib_limit(): void
    {
        $configuration = file_get_contents(__DIR__.'/../../deploy/nginx/palantir-business-uploads.conf');
        $this->assertSame(1, preg_match('~location \x7e "([^"]+quotation-assistant[^"]+)" \{([^}]+)\}~', $configuration, $matches));
        $session = '/miniapp/quotation-assistant/sessions/01a003c0-5cea-7366-ab2a-d0fdf19fdaec';
        $this->assertMatchesRegularExpression('~'.$matches[1].'~', $session.'/template');
        foreach ([$session.'/messages', $session.'/generate', '/miniapp/session', '/reimbursements/uploads', '/quotations'] as $path) {
            $this->assertDoesNotMatchRegularExpression('~'.$matches[1].'~', $path);
        }
        $this->assertStringContainsString('client_max_body_size 21m;', $matches[2]);
        $this->assertStringContainsString('upload_max_filesize=20M', $matches[2]);
        $this->assertStringContainsString('post_max_size=21M', $matches[2]);
    }
}
