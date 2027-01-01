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
                $total = 0.0;
                foreach ($package['contents'] as $line) {
                    $pid = $line['product_id']; $q = max(1, (int) $line['quantity']);
                    $c = get_post_meta($pid, '_sas_ebay_shipping_cost', true);
                    if ($c === '' || get_post_meta($pid, '_sas_ebay_shipping_mode', true) === 'collection') return; // fall back to quoted delivery
                    $a = get_post_meta($pid, '_sas_ebay_additional_shipping_cost', true);
                    $total += (float) $c + ($q - 1) * (float) ($a !== '' ? $a : $c);
                }
                $this->add_rate(array('id' => $this->get_rate_id(), 'label' => $this->title, 'cost' => round($total, 2), 'taxes' => false));
            }
        }
