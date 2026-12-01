<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\FaceService;
use App\Support\AttendanceRules;
use Illuminate\Http\Request;

/** Branch manager: check staff face photos (face attendance) and see how each person checks in. */
class FaceController extends Controller
{
    public function index(Request $r)
    {
        $u = $r->user();
        $people = User::with('role', 'location')->where('status', 'ACTIVE')->where('is_super_admin', false)
            ->when(! $u->isGroupWide(), fn ($q) => $q->where('location_id', $u->location_id))
            ->orderByRaw("face_status = 'PENDING' desc")->orderBy('location_id')->orderBy('name')->get();

        return view('attendance.faces', ['people' => $people, 'on' => AttendanceRules::faceOn()]);
    }

    public function verify(Request $r, User $user)
    {
        FaceService::verify($r->user(), $user, $r->input('decision') === 'approve');

        return back()->with('ok', $user->name.': '.($r->input('decision') === 'approve' ? 'face photo approved' : 'photo rejected — take a new one'));
    }
}
