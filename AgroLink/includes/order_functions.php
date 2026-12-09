<?php
// =====================================================
// Order helper functions (shared by buyer, farmer,
// admin and logistics pages)
// =====================================================

// Order number shown to people, e.g. #00012
function order_number($order_id)
{
    return '#' . str_pad((string) (int) $order_id, 5, '0', STR_PAD_LEFT);
}
// "ready_for_pickup" becomes "Ready for pickup"
function order_status_label($status)
{
    return ucfirst(str_replace('_', ' ', (string) $status));
}

// The 7 steps of a normal order (status value => label on the tracker)
function order_tracker_steps()
{
    return [
        'pending'          => 'Placed',
        'accepted'         => 'Accepted',
        'preparing'        => 'Preparing',
        'ready_for_pickup' => 'Ready',
        'picked_up'        => 'Picked up',
        'in_transit'       => 'On the way',
        'delivered'        => 'Delivered',
    ];
}

// Date and time text, e.g. 11 Nov 2026, 05:21 PM
function order_format_date($timestamp)
{
    return date('d M Y, h:i A', strtotime($timestamp));
}

// Payment method text
function payment_method_label($method)
{
    return ($method === 'demo_online') ? 'Demo Online Payment' : 'Cash on Delivery';
}