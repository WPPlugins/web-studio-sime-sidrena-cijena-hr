(function($){
  'use strict';

  function prepareForm($form){
    var productId=String($form.data('product_id')||'');
    if(!productId) return;
    var $product=$form.closest('.product');
    var $anchor=$product.find('.schr-anchor-price[data-schr-product-id="'+productId+'"]');
    if(!$anchor.length) return;
    if(typeof $anchor.data('schrDefaultHtml')==='undefined'){
      $anchor.data('schrDefaultHtml',$anchor.html());
      $anchor.data('schrDefaultDisplay',$anchor.css('display'));
    }
  }

  $(function(){
    $('form.variations_form').each(function(){prepareForm($(this));});
  });

  $(document).on('woocommerce_variation_has_changed', 'form.variations_form', function(){
    prepareForm($(this));
  });

  $(document).on('found_variation', 'form.variations_form', function(event, variation){
    var $form=$(this);
    prepareForm($form);
    var productId=String($form.data('product_id')||'');
    var $anchor=$form.closest('.product').find('.schr-anchor-price[data-schr-product-id="'+productId+'"]');
    if(!$anchor.length) return;
    if(variation && variation.schr_anchor_inner){
      $anchor.html(variation.schr_anchor_inner).show();
    }else{
      $anchor.hide();
    }
  });

  $(document).on('reset_data hide_variation', 'form.variations_form', function(){
    var $form=$(this);
    prepareForm($form);
    var productId=String($form.data('product_id')||'');
    var $anchor=$form.closest('.product').find('.schr-anchor-price[data-schr-product-id="'+productId+'"]');
    if(!$anchor.length) return;
    var html=$anchor.data('schrDefaultHtml');
    if(typeof html!=='undefined') $anchor.html(html);
    $anchor.show();
  });
})(jQuery);
