@extends('errors::minimal')

@section('title', __('capell-frontend::errors.not_found_title', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
@section('code', '404')
@section('message', __('capell-frontend::errors.not_found_message', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
@section('headline', __('capell-frontend::errors.not_found_headline', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
@section('description', __('capell-frontend::errors.not_found_description', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
