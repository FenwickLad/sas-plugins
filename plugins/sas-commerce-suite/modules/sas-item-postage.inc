<?php
defined('ABSPATH') || exit;

class SAS_Item_Postage_Method extends WC_Shipping_Method {
            public function __construct($instance_id = 0) {
                $this->id = 'sas_item_postage'; $this->instance_id = absint($instance_id);
                $this->method_title = 'SAS item postage'; $this->method_description = 'UK delivery priced from each item\'s postage charge (the same charge as eBay).';
                $this->supports = array('shipping-zones', 'instance-settings');
                $this->title = 'UK delivery (dispatched within 3 working days)'; $this->enabled = 'yes';
                $this->init_settings();
            }
            public function calculate_shipping($package = array()) {
                if (strtoupper($package['destination']['country'] ?? 'GB') !== 'GB') return;
                $pc = strtoupper(preg_replace('/\s+/', '', (string) ($package['destination']['postcode'] ?? '')));
                $remote = (bool) preg_match('/^(HS|ZE|KW|IV|BT|IM|GY|JE|PA(2[0-9]|[3-7][0-9]|80)|PH(1[7-9]|[2-4][0-9]|50)|TR2[1-5]|PO3[0-9]|PO4[01]|AB(3[6-8]|4[45]|5[2-6]))/', $pc);
                $total = 0.0;
                foreach ($package['contents'] as $line) {
                    $pid = $line['product_id']; $q = max(1, (int) $line['quantity']);
                    $c = get_post_meta($pid, '_sas_ebay_shipping_cost', true);
                    if ($c === '' || get_post_meta($pid, '_sas_ebay_shipping_mode', true) === 'collection') return; // fall back to quoted delivery
                    if ($remote && get_post_meta($pid, '_sas_pallet', true)) return; // pallets to Highlands/islands/NI: quoted
                    $a = get_post_meta($pid, '_sas_ebay_additional_shipping_cost', true);
                    $total += (float) $c + ($q - 1) * (float) ($a !== '' ? $a : $c);
                }
                $this->add_rate(array('id' => $this->get_rate_id(), 'label' => $this->title, 'cost' => round($total, 2), 'taxes' => false));
            }
        }
