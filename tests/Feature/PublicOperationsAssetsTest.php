<?php

namespace Tests\Feature;

use Tests\TestCase;

class PublicOperationsAssetsTest extends TestCase
{
    public function test_operations_manifest_and_service_worker_are_public(): void
    {
        $manifest = $this->get('/manifest.webmanifest')->assertOk();
        $this->assertSame('standalone', json_decode($manifest->getContent(), true)['display']);
        $this->get('/service-worker.js')
            ->assertOk()
            ->assertSee("self.addEventListener('push'", false);
    }
}
