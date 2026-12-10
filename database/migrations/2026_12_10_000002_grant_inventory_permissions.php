<?php

use Crater\Models\Company;
use Crater\Models\InventoryWarehouse;
use Illuminate\Database\Migrations\Migration;
use Silber\Bouncer\BouncerFacade;

class GrantInventoryPermissions extends Migration
{
    public function up()
    {
        foreach (Company::all() as $company) {
            BouncerFacade::scope()->to($company->id);

            $superAdmin = BouncerFacade::role()->where('name', 'super admin')->first();

            if ($superAdmin) {
                BouncerFacade::allow($superAdmin)->to('view-inventory', InventoryWarehouse::class);
                BouncerFacade::allow($superAdmin)->to('manage-inventory', InventoryWarehouse::class);
            }
        }
    }

    public function down()
    {
        foreach (Company::all() as $company) {
            BouncerFacade::scope()->to($company->id);

            $superAdmin = BouncerFacade::role()->where('name', 'super admin')->first();

            if ($superAdmin) {
                BouncerFacade::disallow($superAdmin)->to('manage-inventory', InventoryWarehouse::class);
                BouncerFacade::disallow($superAdmin)->to('view-inventory', InventoryWarehouse::class);
            }
        }
    }
}
