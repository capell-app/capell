@extends('errors::minimal')

@section('title', __('capell-frontend::errors.server_error_title', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
@section('code', '500')
@section('message', __('capell-frontend::errors.server_error_message', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
@section('headline', __('capell-frontend::errors.server_error_headline', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
@section('description', __('capell-frontend::errors.server_error_description', [], \Capell\Frontend\Support\Error\ErrorPageLanguage::locale()))
