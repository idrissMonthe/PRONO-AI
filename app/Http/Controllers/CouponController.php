<?php

namespace App\Http\Controllers;

/**
 * Page « Mon coupon » : un coupon personnel construit à la main.
 *
 * Le contenu vit côté navigateur (localStorage, module resources/js/coupon.js).
 * Aucune table SQL ni API n'est nécessaire : le contrôleur rend seulement la
 * vue, et le coupon reste indépendant des combinés générés automatiquement.
 */
class CouponController extends Controller
{
    public function index()
    {
        return view('coupon.index');
    }
}
