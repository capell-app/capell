@extends('errors::minimal')

@section('title', __('capell-frontend::errors.payment_required_title', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
@section('code', '402')
@section('message', __('capell-frontend::errors.payment_required_message', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
@section('headline', __('capell-frontend::errors.payment_required_headline', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
@section('description', __('capell-frontend::errors.payment_required_description', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
